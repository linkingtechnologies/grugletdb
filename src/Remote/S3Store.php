<?php

declare(strict_types=1);

namespace GrugletDB;

require_once __DIR__ . '/../Storage.php';
require_once __DIR__ . '/S3Signer.php';
require_once __DIR__ . '/DistributedControl.php';

// SPDX-License-Identifier: LGPL-3.0-only
// EXPERIMENTAL: remote backend, not production-qualified (see docs/remote/README.md).
// Original transport and CAS adapter; SigV4 implementation recovered from simple-s3.
final class S3Response {
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers
    ) {}

    public function etag(): string {
        $tag = $this->headers['etag'] ?? '';
        if (!preg_match('/\A"[\x21\x23-\x7e]+"\z/D', $tag)) throw new StorageError('Missing or invalid strong ETag');
        return $tag;
    }
}

interface S3Transport {
    public function request(string $method, string $key, array $headers = [], string $body = ''): S3Response;
}

/** Path-style S3 API, no redirects, no write retries. HTTP only on explicit loopback test endpoints. */
final class S3HttpTransport implements S3Transport {
    private string $host;
    private string $base;
    public array $metrics = ['GET' => 0, 'PUT' => 0, 'sent_bytes' => 0, 'received_bytes' => 0];

    public function __construct(
        private S3Signer|RefreshingS3Signer $signer,
        string $endpoint,
        private string $bucket,
        private float $timeout = 10.0,
        bool $allowLoopbackHttp = false
    ) {
        $u = parse_url($endpoint);
        if (
            !$u
                || !isset($u['host'], $u['scheme'])
                || isset($u['user'], $u['pass'])
                || isset($u['user'])
                || isset($u['pass'])
                || isset($u['query'])
                || isset($u['fragment'])
                || !in_array($u['path'] ?? '', ['', '/'], true)
                || !preg_match('/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/D', $bucket)
                || $timeout <= 0
        )
            throw new \InvalidArgumentException('Invalid S3 endpoint/bucket');
        if (
            $u['scheme'] !== 'https'
                && !(
                    $allowLoopbackHttp && $u['scheme'] === 'http' && in_array($u['host'], ['127.0.0.1', '[::1]'], true)
                )
        )
            throw new \InvalidArgumentException('S3 requires HTTPS');
        $this->host = $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        $this->base = $u['scheme'] . '://' . $this->host;
    }

    public function request(string $method, string $key, array $headers = [], string $body = ''): S3Response {
        if (!in_array($method, ['GET', 'PUT'], true)) throw new \InvalidArgumentException('Unsupported method');
        return $this->send($method, $key, $headers, $body);
    }

    /** Dedicated offline maintenance transport; never called by normal writers. */
    public function gcScope(): string {
        return hash('sha256', $this->base . '/' . $this->bucket);
    }

    public function conditionalObjectDelete(string $key, string $etag): S3Response {
        if (!preg_match('/\A[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*\/objects\/[0-9a-f]{64}\z/D', $key))
            throw new StorageError('Invalid GC object key');
        (new S3Response(200, '', ['etag' => $etag]))->etag();
        return $this->send('DELETE', $key, ['if-match' => $etag], '');
    }

    private function send(string $method, string $key, array $headers, string $body): S3Response {
        $path = '/' . $this->bucket . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $headers = array_change_key_case($headers, CASE_LOWER);
        $headers['host'] = $this->host;
        if ($method === 'PUT') {
            $headers['content-length'] = (string) strlen($body);
            $headers['content-type'] = 'application/octet-stream';
        }
        $signer = $this->signer instanceof RefreshingS3Signer ? $this->signer->current() : $this->signer;
        $headers = $signer->signRequest($method, $path, '', $headers, hash('sha256', $body), time());
        $lines = [];
        foreach ($headers as $k => $v) {
            if (preg_match('/[\r\n]/', $k . $v)) throw new StorageError('Invalid HTTP header');
            $lines[] = "$k: $v";
        }
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $lines),
                'content' => $body,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'timeout' => $this->timeout,
                'protocol_version' => 1.1
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]
        ]);
        $this->metrics[$method] = ($this->metrics[$method] ?? 0) + 1;
        $this->metrics['sent_bytes'] += strlen($body);
        $stream = @fopen($this->base . $path, 'rb', false, $context);
        if ($stream === false) throw new StorageError('S3 transport failed (request outcome may be unknown)');
        try {
            $meta = stream_get_meta_data($stream);
            $status = 0;
            $result = [];
            foreach ($meta['wrapper_data'] ?? [] as $line) {
                if (preg_match('/\AHTTP\/\S+ (\d{3})/', $line, $m)) {
                    $status = (int) $m[1];
                    $result = [];
                    continue;
                }
                $pos = strpos($line, ':');
                if ($pos === false) continue;
                $name = strtolower(substr($line, 0, $pos));
                $value = trim(substr($line, $pos + 1));
                // Reject ambiguous response metadata rather than choosing the last ETag,
                // range or framing header. A PUT may already have reached the server.
                if (
                    isset($result[$name])
                        && in_array(
                            $name,
                            ['etag', 'content-range', 'content-length', 'transfer-encoding', 'content-encoding'],
                            true
                        )
                )
                    throw new StorageError('Ambiguous S3 response header');
                $result[$name] = $value;
            }
            if (
                isset($result['transfer-encoding'], $result['content-length'])
                    || isset($result['content-encoding']) && strtolower($result['content-encoding']) !== 'identity'
            )
                throw new StorageError('Unsupported S3 response framing');
            $bytes = stream_get_contents($stream, 67108865);
            $after = stream_get_meta_data($stream);
            if (
                $bytes === false
                    || strlen($bytes) > 67108864
                    || ($after['timed_out'] ?? false)
                    || $status < 200
                    || (
                        isset($result['content-length'])
                            && (
                                !preg_match('/\A[0-9]+\z/D', $result['content-length'])
                                    || (int) $result['content-length'] !== strlen($bytes)
                            )
                    )
            )
                throw new StorageError('Incomplete or invalid S3 response');
            $this->metrics['received_bytes'] += strlen($bytes);
            return new S3Response($status, $bytes, $result);
        } finally {
            fclose($stream);
        }
    }
}

/** Append-only during normal operation. Offline GC is a separate trusted operator protocol, not MaintenanceStore. */
final class S3Store implements ObjectStore, ObjectIdentityStore, CommitStore, AppendOnlyStore, VerifiedRangeStore, FreshReadStore {
    private const LIMIT = 67108832;
    private bool $framedLayout = false;
    private int $freshDepth = 0;
    public array $metrics = ['cas_conflicts' => 0, 'objects_reused' => 0];
    public function __construct(
        private S3Transport $http,
        private string $prefix,
        private ?EncryptionProvider $encryption = null,
        bool $create = false,
        private bool $rangePacks = false,
        private int $transactionReaderLimit = 0,
        private bool $adaptivePolling = true,
        private bool $requestOptimization = true,
        private bool $adaptiveGroupCommit = true
    ) {
        if ($transactionReaderLimit < 0 || $transactionReaderLimit > DistributedQueue::MAX_READERS)
            throw new \InvalidArgumentException("Reader admission limit must be 1..64 (0 disables)");
        if (!preg_match('/\A[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*\z/D', $prefix))
            throw new \InvalidArgumentException('Use a dedicated nonempty S3 prefix');
        $coordinatedMarker = "GrugletDB-s3-v9\n" . $this->identityDomain() . "\n"
            . ($rangePacks && $encryption !== null ? 'framed' : 'classic') . "\n";
        $marker = $coordinatedMarker;
        $r = $this->http->request('GET', $this->key('STORAGE_MODE'));
        $created = false;
        if ($r->status === 404 && $create) {
            $r = $this->http->request('PUT', $this->key('STORAGE_MODE'), ['if-none-match' => '*'], $marker);
            if (!in_array($r->status, [200, 412], true))
                throw new StorageError('Cannot initialize storage mode: HTTP ' . $r->status);
            $created = $r->status === 200;
            $r = $this->http->request('GET', $this->key('STORAGE_MODE'));
        }
        if (
            $r->status !== 200 || !hash_equals($coordinatedMarker, $r->body)
        )
            throw new StorageError('Missing S3 storage mode or encryption domain mismatch');
        $this->framedLayout = $rangePacks && $encryption !== null;
        // Initialize an explicit empty HEAD exactly once. A missing HEAD on any later
        // open is corruption, never an empty database. Incomplete creation fails closed.
        if ($created) {
            $r = $this->http->request(
                'PUT',
                $this->key('HEAD'),
                ['if-none-match' => '*'],
                $this->seal(
                    's3-head:' . $this->prefix,
                    Codec::encode(DistributedControl::initial())
                )
            );
            if ($r->status !== 200) throw new StorageError('Incomplete S3 initialization; do not reuse prefix');
        }
        $this->head();
    }
    private function key(string $suffix): string {
        return $this->prefix . '/' . $suffix;
    }
    public function identityDomain(): string {
        return $this->encryption?->domain() ?? 'plain-sha256';
    }
    /** Logical content identity; independent of the physical generation. */
    public function contentId(string $bytes): string {
        return $this->encryption?->objectId($bytes) ?? Codec::id($bytes);
    }
    private function physicalId(string $bytes, string $generation): string {
        // 64 hex digits: 16 generation + 48 digest. Domain-separated (keyed when encrypted).
        return $generation
            . substr(
                $this->contentId("GrugletDB physical object v8\0" . $generation . "\0" . $this->contentId($bytes)),
                0,
                48
            );
    }
    public function objectId(string $bytes): string {
        if (
            $this->writerGeneration === null
                || $this->writerToken === null
                || $this->writerPid !== getmypid()
                || $this->writerFiber !== \Fiber::getCurrent()
                || $this->writerPoisoned
        )
            throw new Conflict('Physical ID requires active writer admission');
        return $this->physicalId($bytes, sprintf('%016x', $this->writerGeneration));
    }
    private function seal(string $purpose, string $bytes): string {
        return $this->encryption?->seal($purpose, $bytes) ?? $bytes;
    }
    private function open(string $purpose, string $bytes): string {
        return $this->encryption?->open($purpose, $bytes) ?? $bytes;
    }
    public function withFreshReads(callable $work): mixed {
        $this->freshDepth++;
        try {
            return $work();
        } finally {
            $this->freshDepth--;
        }
    }
    private function checkedObject(string $id, string $raw): string {
        $data = $this->decodeObject($id, $raw);
        if (
            !hash_equals($id, $this->physicalId($data, DistributedControl::objectGeneration($id)))
        )
            throw new StorageError('Object identity mismatch');
        return $data;
    }
    public function get(string $id): string {
        return $this->readObject($id);
    }
    /** A control observation is supplied only by trusted internal CAS/validation paths. */
    private function readObject(string $id, ?array $observed = null): string {
        Codec::checkId($id);
        $this->assertNotRetired($id, $observed);
        $r = $this->http->request('GET', $this->key('objects/' . $id));
        if ($r->status !== 200) throw new StorageError('Object read failed: HTTP ' . $r->status);
        return $this->checkedObject($id, $r->body);
    }
    private const FRAME = 16384;
    private const OVERHEAD = 32;
    private const MAX_PACK = 1048576;
    public function supportsVerifiedRanges(): bool {
        return $this->rangePacks && ($this->encryption === null || $this->framedLayout);
    }
    private static function framePurpose(string $id, int $total, int $index): string {
        return 's3-pack-frame-v1:' . $id . ':' . $total . ':' . $index;
    }
    private static function frameTotal(int $n): int {
        return 8 + $n + intdiv($n + self::FRAME - 1, self::FRAME) * self::OVERHEAD;
    }
    private static function frameSize(int $total, int $index): int {
        return min(self::FRAME, $total - $index * self::FRAME);
    }
    private static function packLength(string $header): int {
        if (strlen($header) !== 8 || substr($header, 0, 4) !== 'GDR1')
            throw new StorageError('Invalid framed pack header');
        $n = unpack('N', substr($header, 4))[1];
        if ($n < 8 || $n > self::MAX_PACK) throw new StorageError('Invalid framed pack length');
        return $n;
    }
    private function encodeObject(string $id, string $bytes): string {
        $n = strlen($bytes);
        if (
            !$this->framedLayout
                || $this->encryption === null
                || substr($bytes, 0, 4) !== 'GDP1'
                || $n < 8
                || $n > self::MAX_PACK
        )
            return $this->seal('object:' . $id, $bytes);
        $out = 'GDR1' . pack('N', $n);
        for ($i = 0; $i * self::FRAME < $n; $i++) {
            $chunk = substr($bytes, $i * self::FRAME, self::FRAME);
            $sealed = $this->seal(self::framePurpose($id, $n, $i), $chunk);
            if (strlen($sealed) !== strlen($chunk) + self::OVERHEAD || substr($sealed, 0, 4) !== 'GDE1')
                throw new StorageError('Range packs require GDE1-compatible encryption provider');
            $out .= $sealed;
        }
        return $out;
    }
    private function decodeFrames(string $id, int $total, int $first, int $last, string $raw): string {
        $pos = 0;
        $plain = '';
        for ($i = $first; $i <= $last; $i++) {
            $n = self::frameSize($total, $i);
            if ($n <= 0 || $pos + $n + self::OVERHEAD > strlen($raw)) throw new StorageError('Truncated framed pack');
            $frame = substr($raw, $pos, $n + self::OVERHEAD);
            $pos += $n + self::OVERHEAD;
            if (substr($frame, 0, 4) !== 'GDE1') throw new StorageError('Invalid pack frame');
            $chunk = $this->open(self::framePurpose($id, $total, $i), $frame);
            if (strlen($chunk) !== $n) throw new StorageError('Invalid frame length');
            $plain .= $chunk;
        }
        if ($pos !== strlen($raw)) throw new StorageError('Unexpected trailing frame bytes');
        return $plain;
    }
    private function decodeObject(string $id, string $raw): string {
        if (!$this->framedLayout || substr($raw, 0, 4) !== 'GDR1') {
            $plain = $this->open('object:' . $id, $raw);
            if (
                $this->framedLayout
                    && substr($plain, 0, 4) === 'GDP1'
                    && strlen($plain) >= 8
                    && strlen($plain) <= self::MAX_PACK
            )
                throw new StorageError('Unframed pack in S3 v2');
            return $plain;
        }
        $total = self::packLength(substr($raw, 0, 8));
        if (strlen($raw) !== self::frameTotal($total)) throw new StorageError('Framed pack size mismatch');
        $plain = $this->decodeFrames($id, $total, 0, intdiv($total - 1, self::FRAME), substr($raw, 8));
        if (substr($plain, 0, 4) !== 'GDP1') throw new StorageError('Invalid framed pack content');
        return $plain;
    }
    // Selective adaptation of SlateDB sst_io.rs ReadOnlyObject::read_range
    // (Apache-2.0, copyright 2024 Chris Riccomini; see preserved upstream LICENSE):
    // translate the half-open interval to an inclusive HTTP Range. Unlike the
    // donor, validate the entire response contract and never retry corruption.
    private function readRawRange(string $id, int $offset, int $length, ?int $expectedTotal = null): array {
        $end = $offset + $length - 1;
        $r = $this->http->request('GET', $this->key('objects/' . $id), ['range' => 'bytes=' . $offset . '-' . $end]);
        if (
            $r->status !== 206
                || !preg_match('/\Abytes ([0-9]+)-([0-9]+)\/([0-9]+)\z/D', $r->headers['content-range'] ?? '', $m)
                || $m[1] !== (string) $offset
                || $m[2] !== (string) $end
                || strlen($r->body) !== $length
                || strlen($m[3]) > 8
                || (int) $m[3] <= $end
                || (int) $m[3] > 67108864
                || ($expectedTotal !== null && (int) $m[3] !== $expectedTotal)
        )
            throw new StorageError('Invalid S3 range response');
        return [$r->body, (int) $m[3]];
    }
    private function checkedBlock(string $plain, int $length, string $digest): string {
        if (strlen($plain) !== $length || !hash_equals($digest, Codec::id($plain)))
            throw new StorageError('Verified block digest mismatch');
        return $plain;
    }
    // Physical ranges are read uncached and always authenticated.
    private function cachedRawRange(
        string $id,
        int $start,
        int $size,
        ?int $physical,
        callable $verify,
        bool $allowCache = true
    ): string {
        [$raw] = $this->readRawRange($id, $start, $size, $physical);
        return $verify($raw);
    }
    public function verifiedRange(
        string $id,
        int $offset,
        int $length,
        string $digest,
        ?int $packSize = null
    ): string {
        Codec::checkId($id);
        $this->assertNotRetired($id);
        Codec::checkId($digest);
        if (
            $offset < 4
                || $length < 4
                || $offset > self::MAX_PACK
                || $length > self::MAX_PACK - $offset
                || ($packSize !== null && ($packSize > self::MAX_PACK || $packSize < $offset + $length))
        )
            throw new StorageError('Invalid verified range');
        if (!$this->rangePacks || ($this->encryption !== null && !$this->framedLayout))
            return $this->checkedBlock($this->getRange($id, $offset, $length), $length, $digest);
        if ($this->encryption === null)
            return $this->cachedRawRange(
                $id,
                $offset,
                $length,
                $packSize,
                fn ($raw) => $this->checkedBlock($raw, $length, $digest)
            );
        // New descriptors authenticate the logical pack size. No header GET
        // is needed: the v2 storage marker fixes the physical representation.
        if ($packSize === null) {
            [$header, $physical] = $this->readRawRange($id, 0, 8);
            $total = self::packLength($header);
            if ($physical !== self::frameTotal($total)) throw new StorageError('Framed pack size mismatch');
        } else {
            $total = $packSize;
            $physical = self::frameTotal($total);
        }
        if ($offset + $length > $total) throw new StorageError('Framed pack range mismatch');
        $first = intdiv($offset, self::FRAME);
        $last = intdiv($offset + $length - 1, self::FRAME);
        $start = 8 + $first * (self::FRAME + self::OVERHEAD);
        $end = 8 + $last * (self::FRAME + self::OVERHEAD) + self::frameSize($total, $last) + self::OVERHEAD;
        return $this->cachedRawRange(
            $id,
            $start,
            $end - $start,
            $physical,
            fn ($raw) => $this->checkedBlock(
                substr($this->decodeFrames($id, $total, $first, $last, $raw), $offset - $first * self::FRAME, $length),
                $length,
                $digest
            ),
            $packSize !== null
        );
    }
    public function getRange(string $id, int $offset, int $length): string {
        if ($offset < 0 || $length < 0) throw new StorageError('Invalid range');
        // AEAD and content hash protect an entire immutable block; unverified Range GET is unsafe.
        return substr($this->get($id), $offset, $length);
    }
    public function put(string $bytes): string {
        $observed = $this->assertWriterAdmission();
        $this->assertNotRetired($this->objectId($bytes), $this->requestOptimization ? $observed : null);
        try {
            return $this->putImmutable($bytes);
        } catch (\Throwable $e) {
            $this->writerPoisoned = true;
            throw $e;
        }
    }
    private function putImmutable(string $bytes): string {
        if (strlen($bytes) > self::LIMIT) throw new StorageError('S3 object size limit');
        $id = $this->objectId($bytes);
        $raw = $this->encodeObject($id, $bytes);
        $r = $this->http->request('PUT', $this->key('objects/' . $id), ['if-none-match' => '*'], $raw);
        if ($r->status === 200) return $id;
        if ($r->status === 412) {
            $existing = $this->withFreshReads(fn () => $this->get($id));
            if (!hash_equals($bytes, $existing))
                throw new StorageError('Physical ID collision');
            $this->metrics['objects_reused']++;
            return $id;
        }
        throw new StorageError('Immutable object PUT failed: HTTP ' . $r->status);
    }
    private function readHead(): array {
        [$c, $etag] = $this->readControl();
        return [$c['head'], $etag];
    }
    public function head(): ?string {
        return $this->readHead()[0];
    }
    public function compareAndSwap(?string $expected, string $next): bool {
        Codec::checkId($next);
        [$c, $etag] = $this->readWriterControl();
        if ($c['head'] !== $expected || $c['owner'] !== null) {
            $this->metrics['cas_conflicts']++;
            return false;
        }
        $checked = $this->validateGcPublication($expected, $next, $c);
        if (!$checked) $this->withFreshReads(fn () => $this->get($next));
        $c['head'] = $next;
        return $this->writeControl($c, $etag);
    }
    private function readControl(): array {
        $this->controlMetrics['head_reads']++;
        $r = $this->http->request('GET', $this->key('HEAD'));
        if ($r->status !== 200) throw new StorageError('Control HEAD read failed: HTTP ' . $r->status);
        return [
            DistributedControl::decode($this->open('s3-head:' . $this->prefix, $r->body)),
            $r->etag()
        ];
    }
    private function writeControl(array $control, string $etag, bool $barrierOperation = false): bool {
        $this->controlMetrics['cas_attempts']++;
        if ($control['gc_barrier'] !== null && !$barrierOperation)
            throw new Conflict('GC barrier held');
        // Fresh revision even when the logical HEAD does not change: prevent ABA.
        $control['revision'] = bin2hex(random_bytes(16));
        $encoded = Codec::encode($control);
        DistributedControl::decode($encoded);
        $data = $this->seal('s3-head:' . $this->prefix, $encoded);
        try {
            $r = $this->http->request('PUT', $this->key('HEAD'), ['if-match' => $etag], $data);
        } catch (\Throwable $e) {
            if ($this->writerToken !== null) $this->writerPoisoned = true;
            throw new UnknownCommit('Control update outcome unknown; inspect control state', 0, $e);
        }
        if ($r->status === 200) {
            $this->controlMetrics['cas_success']++;
            return true;
        }
        if (in_array($r->status, [409, 412], true)) {
            $this->controlMetrics['cas_rejected']++;
            return false;
        }
        if ($this->writerToken !== null) $this->writerPoisoned = true;
        throw new UnknownCommit('Control update outcome unknown: HTTP ' . $r->status);
    }
    public function control(): array {
        return $this->readControl()[0];
    }
    // Caller supplies a unique token so an uncertain acquisition can be reconciled.
    public function acquireFence(string $token): int {
        [$c, $etag] = $this->readWriterControl();
        return $this->acquireObservedFence($token, $c, $etag);
    }
    private function acquireObservedFence(string $token, array $c, string $etag): int {
        DistributedControl::checkToken($token);
        if ($c['owner'] !== null) throw new Conflict('Writer fence already held');
        // SlateDB slatedb-txn-obj/src/lib.rs FenceableTransactionalObject::init:
        // checked increment of epoch before CAS, not wall-clock lease expiry.
        if ($c['epoch'] === PHP_INT_MAX) throw new StorageError('Fence epoch exhausted');
        $c['epoch']++;
        $c['owner'] = $token;
        if (!$this->writeControl($c, $etag)) throw new Conflict('Fence acquisition raced');
        return $c['epoch'];
    }
    public function releaseFence(int $epoch, string $token): void {
        [$c, $etag] = $this->readWriterControl();
        DistributedControl::assertOwner($c, $epoch, $token);
        $c['owner'] = null;
        if (!$this->writeControl($c, $etag)) throw new Conflict('Fence release raced');
    }
    public function pin(string $name, ?string $sourceName = null): string {
        DistributedControl::checkName($name);
        if ($sourceName !== null) DistributedControl::checkName($sourceName);
        [$c, $etag] = $this->readControl();
        if ($c['owner'] !== null) throw new Conflict('Writer fence held');
        if (isset($c['pins']['cp:' . $name]) || count($c['pins']) >= 128)
            throw new StorageError('Duplicate checkpoint or limit');
        $entry = CheckpointRoots::newCheckpoint($c['head'], $c['pins'], $sourceName);
        $c['pins']['cp:' . $name] = $entry;
        if (!$this->writeControl($c, $etag)) throw new Conflict('Checkpoint publication raced');
        return $entry['manifest_id'];
    }
    public function unpin(string $name, string $expectedSnapshot, string $expectedRevision): void {
        DistributedControl::checkName($name);
        Codec::checkId($expectedSnapshot);
        [$c, $etag] = $this->readControl();
        if (
            $c['owner'] !== null
                || $c['revision'] !== $expectedRevision
                || ($c['pins']['cp:' . $name]['manifest_id'] ?? null) !== $expectedSnapshot
        )
            throw new Conflict('Checkpoint changed or fence held');
        unset($c['pins']['cp:' . $name]);
        if (!$this->writeControl($c, $etag)) throw new Conflict('Checkpoint removal raced');
    }

    // Adaptive waiting is a scheduling hint only: every decision still reads fresh HEAD and uses CAS.
    private function adaptiveWaitEnabled(): bool {
        return $this->adaptivePolling;
    }
    private const ADMISSION_WAIT_NS = 5000000000;
    private function pollingWait(string $phase, int $attempt, int $deadline, int $baseUs, int $capUs): bool {
        $remaining = intdiv(max(0, $deadline - hrtime(true)), 1000);
        if ($remaining <= 0) return false;
        $ceiling = min($capUs, $baseUs * (1 << min(10, $attempt)), $remaining);
        $delay = random_int(intdiv($ceiling, 2), $ceiling);
        $this->controlMetrics[$phase . '_sleeps']++;
        $this->controlMetrics[$phase . '_wait_us'] += $delay;
        if ($delay > 0) usleep($delay);
        return hrtime(true) < $deadline;
    }
    /** Trusted internal transaction encoding, never accept requests from untrusted clients. */
    public function enqueue(array $request): void {
        DistributedQueue::request($request);
        $raw = Codec::encode($request);
        $id = 't:' . $request['id'];
        $object = $this->objectId($raw);
        // Upload before registration; an interrupted upload may leave an orphan, never a dangling queue entry.
        $this->put($raw);
        $deadline = hrtime(true) + self::ADMISSION_WAIT_NS;
        for ($i = 0; $i < 100; $i++) {
            [$c, $etag] = $this->readControl();
            if ($this->requestOptimization) $this->assertWriterAdmission($c);
            $existing = $c['queue'][$id] ?? $c['receipts'][$id] ?? null;
            if ($existing !== null) {
                if ($existing['object'] !== $object)
                    throw new StorageError('Transaction ID reused with different payload');
                return;
            }
            if (
                $c['owner'] !== null
                    || count($c['queue']) >= DistributedQueue::MAX_PENDING
                    || count($c['queue']) + count($c['receipts']) >= DistributedQueue::MAX_RECEIPTS
                    || !DistributedQueue::fits(
                        array_sum(array_column($c['queue'], 'bytes')),
                        strlen($raw),
                        DistributedQueue::MAX_BYTES
                    )
            ) {
                if ($this->adaptiveWaitEnabled()) {
                    if (!$this->pollingWait('enqueue', $i, $deadline, 10000, 150000)) break;
                } else usleep(10000);
                continue;
            }
            $c['queue'][$id] = ['object' => $object, 'bytes' => strlen($raw), 'snapshot' => $request['snapshot']];
            if ($this->writeControl($c, $etag)) return;
            if ($this->adaptiveWaitEnabled()) {
                if (!$this->pollingWait('enqueue', $i, $deadline, 2000, 40000)) break;
            } else usleep(random_int(500, 3000));
        }
        throw new Conflict('Queue full or coordinator busy; request was not registered');
    }
    /** null means absent (NOT proof of abort); pending cannot be assumed aborted. */
    public function queueResult(string $id): ?array {
        DistributedControl::checkToken($id);
        $c = $this->control();
        $k = 't:' . $id;
        return $c['receipts'][$k] ?? (isset($c['queue'][$k]) ? ['status' => 'pending'] : null);
    }
    /** Acknowledge only a terminal receipt after consuming it. Never reuse that transaction ID. */
    public function acknowledge(string $id, string $object): void {
        $this->acknowledgeReceipt($id, $object, null);
    }
    // Bound attempts and admission wait, not the duration of a blocking transport call.
    private const CLEANUP_ATTEMPTS = 200, CLEANUP_WAIT_NS = 5000000000;
    private static function cleanupBackoff(int $attempt, int $deadline): bool {
        if (hrtime(true) >= $deadline) return false;
        usleep(random_int(500, min(30000, 1000 * (1 + $attempt))));
        return hrtime(true) < $deadline;
    }
    private function acknowledgeReceipt(string $id, string $object, ?array $observed): void {
        DistributedControl::checkToken($id);
        Codec::checkId($object);
        $k = 't:' . $id;
        $deadline = hrtime(true) + self::CLEANUP_WAIT_NS;
        for ($i = 0; $i < self::CLEANUP_ATTEMPTS; $i++) {
            $this->receiptCleanupMetrics['attempts']++;
            [$c, $etag] = $this->readControl();
            $receipt = $c['receipts'][$k] ?? null;
            if ($receipt === null) {
                if (isset($c['queue'][$k])) throw new Conflict('Cannot acknowledge pending transaction');
                return;
            }
            if ($receipt['object'] !== $object || ($observed !== null && $receipt !== $observed))
                throw new Conflict('Receipt identity mismatch');
            if ($c['owner'] !== null) {
                $this->receiptCleanupMetrics['owner_waits']++;
            } else {
                unset($c['receipts'][$k]);
                try {
                    if ($this->writeControl($c, $etag)) return;
                    $this->receiptCleanupMetrics['cas_rejected']++;
                } catch (UnknownCommit $e) {
                    $this->receiptCleanupMetrics['uncertain_updates']++;
                    // Only reconcile this exact terminal receipt, never replay a transaction.
                    // A cleanup within an admitted scope retains the original poison semantics.
                    if ($this->writerToken !== null) throw $e;
                }
            }
            if (!self::cleanupBackoff($i, $deadline)) break;
        }
        throw new Conflict('Receipt acknowledgement contention');
    }
    /** Process-local evidence, not a durable application delivery acknowledgement. */
    private array $deferredReceipts = [];
    private ?int $receiptPid = null;
    private bool $receiptCleanupRunning = false;
    private array $receiptCleanupMetrics = [
        'attempts' => 0,
        'owner_waits' => 0,
        'cas_rejected' => 0,
        'uncertain_updates' => 0,
        'observed' => 0,
        'confirmed_absent' => 0,
        'failures' => 0,
        'overflow' => 0
    ];
    private function rememberReceipt(string $id, array $receipt): void {
        if ($this->receiptPid !== getmypid()) {
            $this->deferredReceipts = [];
            $this->receiptPid = getmypid();
        }
        $this->receiptCleanupMetrics['observed']++;
        if (!isset($this->deferredReceipts[$id]) && count($this->deferredReceipts) >= DistributedQueue::MAX_RECEIPTS) {
            $this->receiptCleanupMetrics['overflow']++;
            return;
        }
        $this->deferredReceipts[$id] = $receipt;
    }
    private function tryReceiptCleanup(): void {
        try {
            $this->retryReceiptCleanup();
        } catch (\Throwable) {
            $this->receiptCleanupMetrics['failures']++;
        }
    }
    /** Same-process diagnostics; IDs are available separately for explicit reconciliation. */
    public function receiptCleanupStatus(): array {
        return $this->receiptCleanupMetrics + [
            'deferred' => $this->receiptPid === getmypid() ? count($this->deferredReceipts) : 0
        ];
    }
    public function deferredReceiptInventory(): array {
        return $this->receiptPid === getmypid() ? $this->deferredReceipts : [];
    }
    /** Retry only exact terminal receipts previously observed by this store, outside writer scopes. */
    public function retryReceiptCleanup(int $limit = 4): array {
        if ($limit < 1 || $limit > DistributedQueue::MAX_RECEIPTS)
            throw new \InvalidArgumentException('Receipt cleanup limit 1..128');
        if ($this->writerToken !== null || $this->receiptCleanupRunning)
            throw new Conflict('Receipt cleanup requires an idle store');
        if ($this->receiptPid !== getmypid()) return $this->receiptCleanupStatus();
        $this->receiptCleanupRunning = true;
        try {
            foreach (array_slice($this->deferredReceipts, 0, $limit, true) as $id => $r) {
                try {
                    $this->acknowledgeReceipt($id, $r['object'], $r);
                    unset($this->deferredReceipts[$id]);
                    $this->receiptCleanupMetrics['confirmed_absent']++;
                } catch (\Throwable) {
                    $this->receiptCleanupMetrics['failures']++;
                }
            }
        } finally {
            $this->receiptCleanupRunning = false;
        }
        return $this->receiptCleanupStatus();
    }
    /** Cooperative leader: a frozen queue is planned under the existing epoch fence. */
    public function drainQueue(callable $plan): int {
        if ($this->writerToken === null)
            return $this->withWriter(fn () => $this->drainQueue($plan));
        [$before, $etag] = $this->readWriterControl();
        if (!$before['queue'] || $before['owner'] !== null) return 0;
        return $this->drainObservedQueue($plan, $before, $etag);
    }
    /** Internal only: a fresh observation, validated membership and its exact ETag. */
    private function drainObservedQueue(callable $plan, array $before, string $etag): int {
        $this->assertWriterAdmission($before);
        if (!$before['queue'] || $before['owner'] !== null) return 0;
        $token = bin2hex(random_bytes(16));
        try {
            $epoch = $this->acquireObservedFence($token, $before, $etag);
        } catch (Conflict) {
            $this->controlMetrics['drain_election_races']++;
            return 0;
        }
        // Never silently release after an unknown outcome; admin reconciles and revokes exact epoch if necessary.
        $c = $this->control();
        DistributedControl::assertOwner($c, $epoch, $token);
        if ($this->requestOptimization) $this->assertWriterAdmission($c);
        $requests = [];
        foreach ($c['queue'] as $key => $p) {
            $raw = $this->withFreshReads(
                fn () => $this->readObject($p['object'], $this->requestOptimization ? $c : null)
            );
            $r = Codec::decode($raw);
            DistributedQueue::request($r);
            if (strlen($raw) !== $p['bytes'] || $key !== 't:' . $r['id'] || $p['snapshot'] !== $r['snapshot'])
                throw new StorageError('Queue request identity mismatch');
            $requests[$r['id']] = $r;
        }
        if (!$requests) {
            $this->releaseFence($epoch, $token);
            return 0;
        }
        [$next, $results] = $plan($c['head'], $requests);
        if (count($results) !== count($requests)) throw new StorageError('Incomplete batch results');
        if ($next !== null) {
            Codec::checkId($next);
            $checked = $this->validateGcPublication($c['head'], $next, $c);
            if (!$checked) $this->withFreshReads(fn () => $this->get($next));
        }
        [$latest, $etag] = $this->readControl();
        DistributedControl::assertOwner($latest, $epoch, $token);
        if ($this->requestOptimization) $this->assertWriterAdmission($latest);
        if ($latest['head'] !== $c['head'] || $latest['queue'] !== $c['queue'])
            throw new Conflict('Queue changed under fence');
        foreach ($requests as $id => $r) {
            $k = 't:' . $id;
            $result = $results[$id] ?? null;
            if (!is_array($result) || !in_array($result['status'] ?? null, ['ok', 'conflict'], true))
                throw new StorageError('Invalid batch result');
            $latest['receipts'][$k] = [
                'object' => $latest['queue'][$k]['object'],
                'status' => $result['status'],
                'head' => $result['status'] === 'ok' ? $result['head'] : null
            ];
            unset($latest['queue'][$k]);
        }
        $latest['head'] = $next ?? $c['head'];
        $latest['owner'] = null;
        try {
            if (!$this->writeControl($latest, $etag)) throw new Conflict('Queue publication fenced out');
        } catch (UnknownCommit $e) {
            throw new UnknownBatchCommit(array_keys($requests), $e);
        }
        $this->controlMetrics['drain_batches']++;
        $this->controlMetrics['drain_transactions'] += count($requests);
        if (count($requests) >= 2) $this->controlMetrics['drain_batches_ge2']++;
        if (count($requests) >= 4) $this->controlMetrics['drain_batches_ge4']++;
        return count($requests);
    }
    /** Bounded synchronous cooperative group commit; after enqueue, failure is unknown unless receipt says otherwise. */
    public function queuedPublish(array $request, callable $plan): string {
        $id = $request['id'];
        $registered = false;
        try {
            $this->enqueue($request);
            $registered = true;
            $deadline = hrtime(true) + 10000000000;
            $attempt = 0;
            $idleSince = null;
            do {
                if ($this->adaptiveWaitEnabled()) {
                    [$observed, $observedEtag] = $this->readControl();
                    $k = 't:' . $id;
                    $r = $observed['receipts'][$k] ?? (isset($observed['queue'][$k]) ? ['status' => 'pending'] : null);
                    // A change of revision alone may be unrelated to this request. Do not reset the backoff.
                } else $r = $this->queueResult($id);
                if ($r !== null && $r['status'] !== 'pending') {
                    // Receipt was already observed; cleanup cannot change the confirmed result.
                    $this->rememberReceipt($id, $r);
                    if ($r['status'] === 'conflict') throw new Conflict('Queued transaction validation conflict');
                    return $r['head'];
                }
                if ($r === null) throw new StorageError('Registered request disappeared');
                // bounded collection window, inspired by BoltDB Batch; no daemon required.
                if ($this->adaptiveWaitEnabled()) {
                    if ($observed['owner'] !== null) {
                        // An observed fence is never revoked: avoid a futile drain (and its GETs).
                        $idleSince = null;
                        $this->controlMetrics['commit_busy_observations']++;
                        if (!$this->pollingWait('commit', $attempt++, $deadline, 4000, 100000)) break;
                        continue;
                    }
                    if ($this->adaptiveGroupCommit) {
                        // Local scheduling only. Never a lease or authority to publish. The
                        // idle-round clock is not restarted by new queue entries/revisions.
                        $idleSince ??= hrtime(true);
                        $elapsed = intdiv(hrtime(true) - $idleSince, 1000);
                        $writers = count($observed['writers']);
                        $depth = count($observed['queue']);
                        $target = min(8, max(2, $writers));
                        $window = $writers <= 1 ? 2000 : ($writers <= 3 ? 16000 : ($writers <= 7 ? 45000 : 80000));
                        if ($depth < $target && $elapsed < $window) {
                            $this->controlMetrics['collection_windows']++;
                            $wait = $window - $elapsed;
                            if (!$this->pollingWait('collection', 0, $deadline, $wait, $wait)) break;
                            continue; // fresh observation after any sleep
                        }
                        // Prefer one deterministic pending ID; an absent or suspended preferred
                        // client cannot monopolize the queue. Fallback is bounded per idle round.
                        $preferred = min(array_keys($observed['queue']));
                        $grace = $window + 20000;
                        if ($preferred !== $k && $elapsed < $grace) {
                            $this->controlMetrics['leader_deferrals']++;
                            $wait = min(10000, $grace - $elapsed);
                            if (!$this->pollingWait('leader', 0, $deadline, $wait, $wait)) break;
                            continue;
                        }
                        if ($preferred !== $k) $this->controlMetrics['leader_fallbacks']++;
                        else $this->controlMetrics['leader_preferred_attempts']++;
                        // No sleep between this observation and the conditional election.
                        // The CAS must still succeed, including if another client ignored hints.
                        $drained = $this->requestOptimization
                            ? $this->drainObservedQueue($plan, $observed, $observedEtag)
                            : $this->drainQueue($plan);
                        if ($drained > 0) $idleSince = null;
                    } else {
                        // Historical alpha.29 scheduling policy.
                        $window = count($observed['queue']) >= 4 ? 0 : 6000;
                        if ($window > 0) {
                            $this->controlMetrics['collection_windows']++;
                            if (!$this->pollingWait('collection', 0, $deadline, $window, $window)) break;
                        }
                        $drained = $this->drainQueue($plan);
                    }
                    if ($drained === 0 && !$this->pollingWait('commit', $attempt++, $deadline, 2000, 80000)) break;
                } else {
                    usleep(3000);
                    $this->drainQueue($plan);
                    usleep(1000);
                }
            } while (hrtime(true) < $deadline);
            throw new UnknownCommit('Queued transaction still unresolved; inspect receipt and fence');
        } catch (UnknownCommit $e) {
            $e->transactionId = $id;
            throw $e;
        } catch (Conflict $e) {
            if (!$registered || isset($r) && $r['status'] === 'conflict') throw $e;
            $u = new UnknownCommit('Queued transaction outcome unknown', 0, $e);
            $u->transactionId = $id;
            throw $u;
        } catch (\Throwable $e) {
            if (!$registered) throw $e;
            $u = new UnknownCommit('Queued transaction outcome unknown', 0, $e);
            $u->transactionId = $id;
            throw $u;
        }
    }
    /** Atomically capture current HEAD and register a non-expiring reader root. */
    public function pinReader(
        string $token,
        ?string $snapshot = null,
        bool $explicit = false,
        bool $transactionLimit = false
    ): ?string {
        DistributedControl::checkToken($token);
        [$c, $etag] = $this->readControl();
        $k = 't:' . $token;
        if (isset($c['readers'][$k])) {
            if ($explicit && $c['readers'][$k]['snapshot'] !== $snapshot) throw new StorageError('Reader token reused');
            return $c['readers'][$k]['snapshot'];
        }
        if ($c['owner'] !== null) throw new Conflict('Writer fence held');
        if (
            $transactionLimit
                && $this->transactionReaderLimit > 0
                && count($c['readers']) >= $this->transactionReaderLimit
        ) {
            $this->controlMetrics['admission_waits']++;
            throw new Conflict('Transaction reader admission backpressure');
        }
        if (count($c['readers']) >= DistributedQueue::MAX_READERS)
            throw new StorageError('Reader pin capacity exceeded');
        $target = $explicit ? $snapshot : $c['head'];
        DistributedQueue::snapshot($target);
        if ($target !== null && $target !== $c['head']) {
            $this->withFreshReads(function () use ($c, $target) {
                $h = $c['head'];
                $seen = [];
                while ($h !== null && $h !== $target) {
                    if (isset($seen[$h])) throw new StorageError('Manifest cycle');
                    $seen[$h] = true;
                    $h = Codec::decode($this->get($h))['parent'] ?? null;
                }
                if ($h !== $target) throw new StorageError('Reader snapshot not in confirmed history');
            });
        }
        $c['readers'][$k] = ['snapshot' => $target];
        if (!$this->writeControl($c, $etag)) throw new Conflict('Reader pin raced');
        return $target;
    }
    /** Only the owner may release a reader token; admin must ensure reader really stopped. */
    public function unpinReader(string $token, ?string $snapshot): void {
        DistributedControl::checkToken($token);
        DistributedQueue::snapshot($snapshot);
        [$c, $etag] = $this->readControl();
        $k = 't:' . $token;
        if ($c['owner'] !== null || !isset($c['readers'][$k]) || $c['readers'][$k]['snapshot'] !== $snapshot)
            throw new Conflict('Reader pin changed or fence held');
        unset($c['readers'][$k]);
        if (!$this->writeControl($c, $etag)) throw new Conflict('Reader release raced');
    }

    /** Failed cleanup is recorded; never mask a committed transaction with a cleanup error. */
    public array $unresolvedReaderPins = [];
    public function acquireTransactionPin(string $token, ?string $snapshot, bool $explicit): ?string {
        if (
            $this->writerToken === null
                && !$this->pinCleanupRunning
                && $this->closedPinsPid === getmypid()
                && ($this->closedReaderPins || $this->closedWriterPins)
        )
            $this->retryClosedPinCleanup();
        $deadline = hrtime(true) + self::ADMISSION_WAIT_NS;
        for ($i = 0; $i < 100; $i++) {
            try {
                return $this->pinReader($token, $snapshot, $explicit, true);
            } catch (Conflict) {
                if ($this->adaptiveWaitEnabled()) {
                    if (!$this->pollingWait('reader', $i, $deadline, 5000, 200000)) break;
                } else
                    usleep(
                        $this->transactionReaderLimit > 0
                            ? random_int(2000, min(30000, 5000 + 1000 * $i))
                            : random_int(1000, 5000)
                    );
            } catch (UnknownCommit $e) {
                $this->unresolvedReaderPins[$token] = 'acquisition outcome unknown';
                $e->transactionId = $token;
                throw $e;
            }
        }
        throw new Conflict('Reader registration contention');
    }
    public function releaseTransactionPin(string $token, ?string $snapshot): void {
        $deadline = hrtime(true) + self::CLEANUP_WAIT_NS;
        for ($i = 0; $i < self::CLEANUP_ATTEMPTS; $i++) {
            try {
                [$c, $etag] = $this->readControl();
                $k = 't:' . $token;
                if (!isset($c['readers'][$k])) {
                    unset($this->unresolvedReaderPins[$token]);
                    return;
                }
                if ($c['readers'][$k]['snapshot'] !== $snapshot) throw new StorageError('Reader snapshot mismatch');
                if ($c['owner'] === null) {
                    unset($c['readers'][$k]);
                    if ($this->writeControl($c, $etag)) {
                        unset($this->unresolvedReaderPins[$token]);
                        return;
                    }
                }
            } catch (UnknownCommit) {
                /* reconcile by reading control again */
            } catch (\Throwable) {
                break;
            }
            if (!self::cleanupBackoff($i, $deadline)) break;
        }
        $this->unresolvedReaderPins[$token] = 'release not confirmed; inspect control';
    }
    /** Trusted isolated-prefix restore. Never reuse a previously active prefix. */
    public function initialReplicaId(string $bytes): string {
        return $this->physicalId($bytes, '0000000000000001');
    }
    /** Publish the entire restored chain and its checkpoint roots in one CAS. */
    public function publishPortableReplica(string $head, array $pins): void {
        [$c, $etag] = $this->readWriterControl();
        if ($c['head'] !== null
            || $c['epoch'] !== 0
            || $c['object_generation'] !== 1
            || $c['owner'] !== null
            || $c['gc_barrier'] !== null
            || $c['gc_intent'] !== null
            || $c['pins']
            || $c['queue']
            || $c['receipts']
            || $c['readers']
            || $c['writers'] !== ['w:' . $this->writerToken => true])
            throw new Conflict('Restore destination not exclusively empty');
        $this->validateGcPublication(null, $head, $c, false);
        $h = $head;
        $seen = [];
        while ($h !== null) {
            if (isset($seen[$h])) throw new StorageError('Replica cycle');
            $seen[$h] = true;
            $h = Codec::decode($this->readObject($h, $this->requestOptimization ? $c : null))[
                'parent'
            ];
        }
        foreach ($pins as $pin)
            if (!isset($seen[$pin['manifest_id'] ?? '']))
                throw new StorageError('Replica checkpoint outside restored history');
        $c['head'] = $head;
        $c['pins'] = $pins;
        if (!$this->writeControl($c, $etag)) throw new Conflict('Replica publication raced');
    }

    // Admission: non-expiring writer registrations in the same CAS as HEAD.
    private ?string $writerToken = null;
    private ?int $writerGeneration = null;
    private ?int $writerPid = null;
    private ?\Fiber $writerFiber = null;
    private bool $writerPoisoned = false;
    public array $unresolvedWriterPins = [];
    public function __clone() {
        throw new StorageError('S3 store cannot be cloned');
    }
    public function __serialize(): array {
        throw new StorageError('S3 store cannot be serialized');
    }
    private function assertWriterContext(): void {
        if (
            $this->writerToken === null
                || $this->writerPid !== getmypid()
                || $this->writerFiber !== \Fiber::getCurrent()
                || $this->writerPoisoned
        )
            throw new Conflict('Active writer scope required');
    }
    private function assertWriterAdmission(?array $observed = null): ?array {
        $this->assertWriterContext();
        $c = $observed ?? $this->control();
        if (
            !isset($c['writers']['w:' . $this->writerToken])
                || $c['gc_barrier'] !== null
                || $c['object_generation'] !== $this->writerGeneration
        )
            throw new Conflict('Writer admission missing or GC barrier held');
        return $c;
    }
    /** Same fresh observation supplies membership, owner, revision and conditional ETag. */
    private function readWriterControl(): array {
        if (!$this->requestOptimization) {
            $this->assertWriterAdmission();
            return $this->readControl();
        }
        $this->assertWriterContext();
        [$c, $etag] = $this->readControl();
        $this->assertWriterAdmission($c);
        $this->controlMetrics['admission_reads_saved']++;
        return [$c, $etag];
    }
    /** Scope covers preparation, publication and completion; never auto-expire a crashed writer. */
    public function withWriter(callable $work): mixed {
        if ($this->receiptCleanupRunning || $this->pinCleanupRunning) throw new Conflict('Cleanup in progress');
        if ($this->writerToken !== null) {
            $this->assertWriterAdmission();
            return $work();
        }
        $token = bin2hex(random_bytes(16));
        $k = 'w:' . $token;
        $admitted = false;
        $deadline = hrtime(true) + self::ADMISSION_WAIT_NS;
        for ($i = 0; $i < 100; $i++) {
            [$c, $etag] = $this->readControl();
            if ($c['gc_barrier'] !== null) throw new Conflict('GC barrier held');
            if ($c['owner'] !== null || count($c['writers']) >= 32) {
                if ($this->adaptiveWaitEnabled()) {
                    if (!$this->pollingWait('writer', $i, $deadline, 5000, 150000)) break;
                } else usleep(random_int(1000, 5000));
                continue;
            }
            $c['writers'][$k] = true;
            try {
                if ($this->writeControl($c, $etag)) {
                    $admitted = true;
                    break;
                }
            } catch (UnknownCommit $e) {
                $this->unresolvedWriterPins[$token] = 'admission unknown; no upload attempted';
                throw $e;
            }
            if ($this->adaptiveWaitEnabled()) {
                if (!$this->pollingWait('writer', $i, $deadline, 2000, 40000)) break;
            } else usleep(random_int(1000, 5000));
        }
        if (!$admitted) throw new Conflict('Writer admission contention or capacity');
        $this->writerGeneration = $c['object_generation'];
        $this->writerToken = $token;
        $this->writerPid = getmypid();
        $this->writerFiber = \Fiber::getCurrent();
        $this->writerPoisoned = false;
        try {
            return $work();
        } catch (UnknownCommit $e) {
            $this->writerPoisoned = true;
            throw $e;
        } finally {
            // Never let an inherited child scope release its parent's registration.
            if ($this->writerPid === getmypid() && $this->writerFiber === \Fiber::getCurrent()) {
                if ($this->writerPoisoned)
                    $this->unresolvedWriterPins[$token] = 'upload/publication uncertain; external exclusion required';
                else {
                    $this->ownClosedPins();
                    if (count($this->closedWriterPins) < 128) $this->closedWriterPins[$token] = true;
                    else $this->unresolvedWriterPins[$token] = 'closed writer evidence capacity';
                }
            }

            $cleanupHere = $this->writerPid === getmypid()
                && $this->writerFiber === \Fiber::getCurrent()
                && !$this->writerPoisoned;
            $this->writerGeneration = null;
            $this->writerToken = null;
            $this->writerPid = null;
            $this->writerFiber = null;
            $this->writerPoisoned = false;
            // Run after releasing writer admission, so uncertain cleanup cannot poison the commit scope.
            if ($cleanupHere) {
                $this->retryClosedPinCleanup();
                if (!$this->receiptCleanupRunning && $this->deferredReceipts) $this->tryReceiptCleanup();
            }
        }
    }
    private array $controlMetrics = [
        'cas_attempts' => 0,
        'cas_success' => 0,
        'cas_rejected' => 0,
        'admission_waits' => 0,
        'pin_batch_cas' => 0,
        'pins_released' => 0,
        'pin_cleanup_failures' => 0,
        'head_reads' => 0,
        'reader_sleeps' => 0,
        'reader_wait_us' => 0,
        'writer_sleeps' => 0,
        'writer_wait_us' => 0,
        'enqueue_sleeps' => 0,
        'enqueue_wait_us' => 0,
        'commit_sleeps' => 0,
        'commit_wait_us' => 0,
        'collection_sleeps' => 0,
        'collection_wait_us' => 0,
        'commit_busy_observations' => 0,
        'collection_windows' => 0,
        'admission_reads_saved' => 0,
        'gc_guard_reads_saved' => 0,
        'publication_duplicate_gets_saved' => 0,
        'publication_validation_objects' => 0,
        'drain_batches' => 0,
        'drain_transactions' => 0,
        'drain_batches_ge2' => 0,
        'drain_batches_ge4' => 0,
        'drain_election_races' => 0,
        'leader_deferrals' => 0,
        'leader_sleeps' => 0,
        'leader_wait_us' => 0,
        'leader_fallbacks' => 0,
        'leader_preferred_attempts' => 0
    ];
    private array $closedReaderPins = [], $closedWriterPins = [];
    private ?int $closedPinsPid = null;
    private bool $pinCleanupRunning = false;
    private function ownClosedPins(): void {
        if ($this->closedPinsPid !== getmypid()) {
            $this->closedReaderPins = [];
            $this->closedWriterPins = [];
            $this->closedPinsPid = getmypid();
        }
    }
    /** Internal transaction close path; never use for a live reader. */
    public function releaseClosedTransactionPin(string $token, ?string $snapshot): void {
        DistributedControl::checkToken($token);
        DistributedQueue::snapshot($snapshot);
        $this->ownClosedPins();
        if (
            $this->writerToken !== null
                && ($this->writerPid !== getmypid() || $this->writerFiber !== \Fiber::getCurrent())
        ) {
            $this->unresolvedReaderPins[$token] = 'close outside owning writer context';
            return;
        }
        if (count($this->closedReaderPins) >= 128 && !array_key_exists($token, $this->closedReaderPins)) {
            $this->unresolvedReaderPins[$token] = 'closed reader evidence capacity';
            return;
        }
        $this->closedReaderPins[$token] = $snapshot;
        if ($this->writerToken === null && !$this->pinCleanupRunning) $this->retryClosedPinCleanup();
    }
    public function controlContentionStatus(): array {
        return $this->controlMetrics + [
            'deferred_readers' => $this->closedPinsPid === getmypid() ? count($this->closedReaderPins) : 0,
            'deferred_writers' => $this->closedPinsPid === getmypid() ? count($this->closedWriterPins) : 0
        ];
    }
    /** Remove only exact registrations known closed in this process, never an uncertain admission/publication. */
    public function retryClosedPinCleanup(): array {
        if ($this->writerToken !== null || $this->pinCleanupRunning)
            throw new Conflict('Pin cleanup requires idle store');
        $this->ownClosedPins();
        if (!$this->closedReaderPins && !$this->closedWriterPins) return $this->controlContentionStatus();
        $this->pinCleanupRunning = true;
        $deadline = hrtime(true) + self::CLEANUP_WAIT_NS;
        try {
            for ($i = 0; $i < self::CLEANUP_ATTEMPTS; $i++) {
                try {
                    [$c, $etag] = $this->readControl();
                    $readers = [];
                    $writers = [];
                    foreach ($this->closedReaderPins as $t => $snapshot) {
                        $k = 't:' . $t;
                        if (!isset($c['readers'][$k])) {
                            unset($this->closedReaderPins[$t], $this->unresolvedReaderPins[$t]);
                            continue;
                        }
                        if ($c['readers'][$k]['snapshot'] !== $snapshot)
                            throw new StorageError('Closed reader identity mismatch');
                        $readers[] = $t;
                    }
                    foreach ($this->closedWriterPins as $t => $_) {
                        if (!isset($c['writers']['w:' . $t])) {
                            unset($this->closedWriterPins[$t], $this->unresolvedWriterPins[$t]);
                            continue;
                        }
                        $writers[] = $t;
                    }
                    if (!$readers && !$writers) return $this->controlContentionStatus();
                    if ($c['owner'] === null) {
                        foreach ($readers as $t) unset($c['readers']['t:' . $t]);
                        foreach ($writers as $t) unset($c['writers']['w:' . $t]);
                        $this->controlMetrics['pin_batch_cas']++;
                        if ($this->writeControl($c, $etag)) {
                            $this->controlMetrics['pins_released'] += count($readers) + count($writers);
                            foreach ($readers as $t)
                                unset($this->closedReaderPins[$t], $this->unresolvedReaderPins[$t]);
                            foreach ($writers as $t)
                                unset($this->closedWriterPins[$t], $this->unresolvedWriterPins[$t]);
                            return $this->controlContentionStatus();
                        }
                    }
                } catch (UnknownCommit) {
                    /* reconcile exact closed tokens after uncertain CAS */
                } catch (\Throwable) {
                    break;
                }
                if (!self::cleanupBackoff($i, $deadline)) break;
            }
            $this->controlMetrics['pin_cleanup_failures']++;
            foreach ($this->closedReaderPins as $t => $_)
                $this->unresolvedReaderPins[$t] = 'closed reader release not confirmed';
            foreach ($this->closedWriterPins as $t => $_)
                $this->unresolvedWriterPins[$t] = 'closed writer release not confirmed';
            return $this->controlContentionStatus();
        } finally {
            $this->pinCleanupRunning = false;
        }
    }
    /** M11.9: administrative recovery, not lease expiry or proof of client death. */
    private function requireLifecycle(): void {
        if ($this->writerToken !== null) throw new Conflict('Lifecycle recovery cannot run inside a writer scope');
    }
    private static function lifecycleSummary(array $c): array {
        $blockers = [];
        foreach (['writers', 'readers', 'queue', 'receipts'] as $k) if ($c[$k]) $blockers[] = $k;
        if ($c['owner'] !== null) $blockers[] = 'owner';
        if ($c['gc_barrier'] !== null) $blockers[] = 'gc_barrier';
        if ($c['gc_intent'] !== null) $blockers[] = 'gc_intent';
        return [
            'format' => $c['format'],
            'revision' => $c['revision'],
            'epoch' => $c['epoch'],
            'object_generation' => $c['object_generation'],
            'writers' => count($c['writers']),
            'readers' => count($c['readers']),
            'pending' => count($c['queue']),
            'receipts' => count($c['receipts']),
            'receipt_ok' => count(array_filter($c['receipts'], fn ($r) => $r['status'] === 'ok')),
            'receipt_conflict' => count(array_filter($c['receipts'], fn ($r) => $r['status'] === 'conflict')),
            'owner_held' => $c['owner'] !== null,
            'barrier_held' => $c['gc_barrier'] !== null,
            'intent_active' => $c['gc_intent'] !== null,
            'maintenance_blockers' => $blockers,
            'barrier_ready_at_observation' => !$blockers,
            'client_death_verified' => false
        ];
    }
    public function lifecycleStatus(): array {
        $this->requireLifecycle();
        return self::lifecycleSummary($this->control());
    }
    /** Explicit operator inventory: transaction/object IDs, no request payloads or credentials. */
    public function lifecycleInventory(): array {
        $this->requireLifecycle();
        $c = $this->control();
        return ['revision' => $c['revision'], 'pending' => $c['queue'], 'receipts' => $c['receipts']];
    }
    /** Bounded read-only outcome observation. Receipt and history are never an instruction to retry. */
    public function lifecycleTransactionStatus(string $id, int $limit = 10000): array {
        $this->requireLifecycle();
        DistributedControl::checkToken($id);
        if ($limit < 1 || $limit > 100000) throw new StorageError('History scan limit must be 1..100000');
        $c = $this->control();
        $k = 't:' . $id;
        $receipt = $c['receipts'][$k] ?? null;
        $n = 0;
        $status = 'unknown';
        $reason = 'not_in_available_history';
        if (isset($c['queue'][$k])) {
            $status = 'pending';
            $reason = 'durable_queue';
        } elseif ($receipt !== null) {
            $status = $receipt['status'] === 'ok' ? 'committed' : 'conflict';
            $reason = 'terminal_receipt';
        } else {
            $h = $c['head'];
            $seen = [];
            try {
                while ($h !== null && $n < $limit) {
                    if (isset($seen[$h])) throw new StorageError('History cycle');
                    $seen[$h] = true;
                    $m = $this->withFreshReads(fn () => Codec::decode($this->get($h)));
                    $n++;
                    if (
                        ($m['format'] ?? null) !== ManifestMetadata::FORMAT
                            || ($m['engine'] ?? null) !== 'lsm-binary'
                            || !array_key_exists('parent', $m)
                            || !is_array($m['state'] ?? null)
                    )
                        throw new StorageError('Invalid manifest history');
                    $parent = $m['parent'];
                    if ($parent !== null) {
                        if (!is_string($parent)) throw new StorageError('Invalid parent');
                        Codec::checkId($parent);
                    }
                    if (
                        array_key_exists('history_truncated', $m)
                            && ($m['history_truncated'] !== true || $parent !== null)
                    )
                        throw new StorageError('Invalid history boundary');
                    $tx = $m['tx'] ?? null;
                    $txs = $m['txs'] ?? [];
                    if ($tx !== null) {
                        if (!is_string($tx)) throw new StorageError('Invalid transaction ID');
                        DistributedControl::checkToken($tx);
                    }
                    if (!is_array($txs) || !array_is_list($txs)) throw new StorageError('Invalid batch IDs');
                    foreach ($txs as $t) {
                        if (!is_string($t)) throw new StorageError('Invalid batch ID');
                        DistributedControl::checkToken($t);
                    }
                    if ($tx === $id || in_array($id, $txs, true)) {
                        $status = 'committed';
                        $reason = 'retained_history_match';
                        break;
                    }
                    $h = $parent;
                }
                if ($status === 'unknown' && $h !== null) $reason = 'scan_limit';
            } catch (StorageError $e) {
                $status = 'unknown';
                $reason = 'history_unavailable';
            }
        }
        if ($this->control()['revision'] !== $c['revision']) {
            $status = 'changed_during_observation';
            $reason = 'control_changed';
            $receipt = null;
        }
        return [
            'status' => $status,
            'reason' => $reason,
            'receipt' => $receipt,
            'revision' => $c['revision'],
            'manifests_examined' => $n,
            'retry_authorized' => false
        ];
    }
    /** Point-in-time remote gauges; no identifiers or user-controlled labels. */
    public function lifecyclePrometheus(): string {
        $s = $this->lifecycleStatus();
        $out = [];
        foreach (
            [
                'writers',
                'readers',
                'pending',
                'receipts',
                'receipt_ok',
                'receipt_conflict',
                'owner_held',
                'barrier_held',
                'intent_active',
                'barrier_ready_at_observation'
            ] as $k
        ) {
            $name = 'grugletdb_remote_' . $k;
            $out[] = '# TYPE ' . $name . ' gauge';
            $out[] = $name . ' ' . (int) $s[$k];
        }
        return implode("\n", $out) . "\n";
    }
    private static function lifecycleAfter(array $c): array {
        if ($c['gc_barrier'] !== null || $c['gc_intent'] !== null)
            throw new Conflict('Resolve GC barrier/intent with its own protocol first');
        if (!$c['writers'] && !$c['readers'] && $c['owner'] === null)
            throw new Conflict('No registrations or owner to recover');
        if ($c['epoch'] === PHP_INT_MAX) throw new StorageError('Fence epoch exhausted');
        $c['epoch']++;
        $c['owner'] = null;
        $c['writers'] = [];
        $c['readers'] = [];
        // Do not delete, move or acknowledge durable pending requests or receipts.
        return $c;
    }
    private static function lifecycleStateDigest(array $c, bool $omitRevision = false): string {
        if ($omitRevision) unset($c['revision']);
        return Codec::id(Codec::encode($c));
    }
    private function lifecyclePlanFor(array $c): array {
        $next = self::lifecycleAfter($c);
        $p = [
            'format' => 'grugletdb-lifecycle-recovery-v1',
            'scope' => $this->gcScope(),
            'revision' => $c['revision'],
            'before' => self::lifecycleStateDigest($c),
            'after_without_revision' => self::lifecycleStateDigest($next, true),
            'remove_writers' => count($c['writers']),
            'remove_readers' => count($c['readers']),
            'clear_owner' => $c['owner'] !== null,
            'preserve_pending' => count($c['queue']),
            'preserve_receipts' => count($c['receipts']),
            'external_exclusion_required' => true,
            'deletion_authorized' => false
        ];
        $p['digest'] = Codec::id(Codec::encode($p));
        return $p;
    }
    public function lifecycleRecoveryPlan(): array {
        $this->requireLifecycle();
        return $this->lifecyclePlanFor($this->control());
    }
    private function checkLifecyclePlan(array $p, string $digest): void {
        Codec::checkId($digest);
        $actual = $p['digest'] ?? null;
        unset($p['digest']);
        if (
            $actual !== $digest
                || !hash_equals($digest, Codec::id(Codec::encode($p)))
                || ($p['format'] ?? null) !== 'grugletdb-lifecycle-recovery-v1'
                || ($p['scope'] ?? null) !== $this->gcScope()
        )
            throw new StorageError('Recovery plan digest or scope mismatch');
        foreach (['before', 'after_without_revision'] as $k) {
            if (!is_string($p[$k] ?? null)) throw new StorageError('Invalid recovery plan');
            Codec::checkId($p[$k]);
        }
        if (!is_string($p['revision'] ?? null)) throw new StorageError('Invalid recovery revision');
        DistributedControl::checkToken($p['revision']);
    }
    /** All clients AND in-flight requests must be externally excluded throughout recovery.
     * This explicit attestation is not a storage/IAM fence. Never use as an online cleanup.
     * One CAS only: no automatic retry after conflict or an ambiguous response.
     */
    public function applyLifecycleRecovery(array $plan, string $digest, bool $externallyQuiesced): array {
        $this->requireLifecycle();
        if (!$externallyQuiesced) throw new StorageError('External client and in-flight request exclusion required');
        $this->checkLifecyclePlan($plan, $digest);
        [$c, $etag] = $this->readControl();
        if ($plan !== $this->lifecyclePlanFor($c))
            throw new Conflict('Recovery plan stale; inspect and obtain fresh approval');
        $next = self::lifecycleAfter($c);
        if (!$this->writeControl($next, $etag)) throw new Conflict('Recovery CAS raced; no automatic retry');
        return [
            'status' => 'applied',
            'epoch' => $next['epoch'],
            'removed_writers' => count($c['writers']),
            'removed_readers' => count($c['readers']),
            'owner_cleared' => $c['owner'] !== null,
            'pending_preserved' => count($c['queue']),
            'receipts_preserved' => count($c['receipts']),
            'deletion_authorized' => false,
            'retry_authorized' => false
        ];
    }
    /** Read-only observation, never claims which actor performed a matching change. */
    public function reconcileLifecycleRecovery(array $plan, string $digest): array {
        $this->requireLifecycle();
        $this->checkLifecyclePlan($plan, $digest);
        $c = $this->control();
        $status = self::lifecycleStateDigest($c) === $plan['before']
            ? 'original_state_observed'
            : (
                self::lifecycleStateDigest($c, true) === $plan['after_without_revision']
                    ? 'expected_state_observed'
                    : 'different_state_observed'
            );
        return [
            'status' => $status,
            'current' => self::lifecycleSummary($c),
            'retry_authorized' => false,
            'deletion_authorized' => false
        ];
    }

    /** Admission and barrier acquisition serialize on HEAD; this API performs NO deletion. */
    public function acquireGcBarrier(string $token): int {
        DistributedControl::checkToken($token);
        [$c, $etag] = $this->readControl();
        if (
            $c['owner'] !== null
                || $c['writers']
                || $c['readers']
                || $c['queue']
                || $c['receipts']
                || $c['gc_intent'] !== null
        )
            throw new Conflict('GC barrier requires drained writers, readers, queue and receipts');
        if ($c['epoch'] === PHP_INT_MAX) throw new StorageError('Fence epoch exhausted');
        $c['epoch']++;
        $c['owner'] = $token;
        $c['gc_barrier'] = $token;
        if (!$this->writeControl($c, $etag, true)) throw new Conflict('GC barrier acquisition raced');
        return $c['epoch'];
    }
    public function releaseGcBarrier(int $epoch, string $token): void {
        [$c, $etag] = $this->readControl();
        DistributedControl::assertOwner($c, $epoch, $token);
        if ($c['gc_barrier'] !== $token) throw new Conflict('Not a GC barrier');
        if ($c['gc_intent'] !== null) throw new Conflict('GC intent unresolved');
        $c['gc_barrier'] = null;
        $c['owner'] = null;
        if (!$this->writeControl($c, $etag, true)) throw new Conflict('GC barrier release raced');
    }

    private function assertNotRetired(string $id, ?array $observed = null): void {
        DistributedControl::objectGeneration($id);
        if ($observed !== null) $this->controlMetrics['gc_guard_reads_saved']++;
        if (isset(($observed ?? $this->control())['gc_intent']['targets'][$id]))
            throw new StorageError('Object scheduled for online GC');
    }
    /** Validate every newly reachable manifest and object; no cross-operation cache.
     * v9: a confirmed writer registration excludes any new GC intent. The current
     * intent may only disappear, so its observed targets are a conservative superset.
     * Administrative recovery still requires external exclusion of live clients.
     */
    private function validateGcPublication(
        ?string $base,
        string $next,
        array $control,
        bool $skipDuplicateNext = true
    ): bool {
        require_once __DIR__ . '/../ManifestMetadata.php';
        $optimized = $this->requestOptimization;
        if ($optimized) $this->assertWriterAdmission($control);
        $this->withFreshReads(function () use ($base, $next, $control, $optimized) {
            $verified = [];
            $reader = function (string $id) use ($control, $optimized, &$verified): string {
                $bytes = $this->readObject($id, $optimized ? $control : null);
                $this->controlMetrics['publication_validation_objects']++;
                if ($optimized && count($verified) < 8192) $verified[$id] = true;
                return $bytes;
            };
            $metadata = new ManifestMetadata($this, 4194304, $reader);
            $seen = [];
            $h = $next;
            while ($h !== $base) {
                if ($h === null || isset($seen[$h]))
                    throw new StorageError('Publication must extend confirmed binary history');
                $seen[$h] = true;
                $m = $metadata->read($h, 'lsm-binary', true);
                foreach (ManifestMetadata::objects($m['state']) as $id) {
                    if ($optimized && isset($verified[$id])) {
                        $this->controlMetrics['publication_duplicate_gets_saved']++;
                        continue;
                    }
                    $reader($id);
                }
                $h = $m['parent'];
            }
        });
        // The next manifest was already fetched, authenticated and decoded.
        if ($optimized && $skipDuplicateNext && $next !== $base) {
            $this->controlMetrics['publication_duplicate_gets_saved']++;
            return true;
        }
        return false;
    }
    public function recoverableGcControl(int $epoch, string $token, ?string $revision = null): array {
        $this->gcScope();
        $c = $this->control();
        DistributedControl::assertOwner($c, $epoch, $token);
        if ($c['gc_barrier'] !== $token || ($revision !== null && $revision !== $c['revision']))
            throw new Conflict('GC barrier changed');
        return $c;
    }
    /** Recompute the mark phase; atomically advance the object generation. */
    public function beginGcIntent(array $plan, int $epoch, string $token, string $digest): array {
        require_once __DIR__ . '/RemoteGarbageCollector.php';
        $c = $this->recoverableGcControl($epoch, $token);
        if ($c['gc_intent'] !== null) throw new Conflict('GC intent already active');
        if (!is_array($plan['inventory'] ?? null) || ($plan['digest'] ?? null) !== $digest)
            throw new StorageError('GC approval mismatch');
        $fresh = RemoteGarbageCollector::plan(openDatabase('lsm-o1', $this, 0), $plan['inventory'], $epoch, $token);
        if ($fresh !== $plan || !hash_equals($fresh['digest'], $digest)) throw new Conflict('GC plan changed');
        if (!$fresh['candidates']) throw new StorageError('No GC candidates');
        [$c, $etag] = $this->readControl();
        DistributedControl::assertOwner($c, $epoch, $token);
        if ($c['gc_barrier'] !== $token || $c['revision'] !== $fresh['revision'] || $c['gc_intent'] !== null)
            throw new Conflict('GC intent raced');
        $targets = [];
        foreach ($fresh['candidates'] as $a) {
            $id = $a['id'];
            if (strcmp(DistributedControl::objectGeneration($id), sprintf('%016x', $c['object_generation'])) > 0)
                throw new StorageError('Future generation candidate');
            $targets[$id] = $a['etag'];
        }
        if (count($targets) > DistributedControl::MAX_GC_TARGETS)
            throw new StorageError('Active GC intent capacity exceeded');
        if ($c['object_generation'] === PHP_INT_MAX) throw new StorageError('Object generation exhausted');
        $c['object_generation']++;
        // Advance the generation, install the intent and reopen admissions in one CAS.
        $c['gc_intent'] = ['digest' => $digest, 'targets' => $targets, 'epoch' => $epoch, 'token' => $token];
        $c['gc_barrier'] = null;
        $c['owner'] = null;
        if (!$this->writeControl($c, $etag, true)) throw new Conflict('GC intent raced');
        return [
            'digest' => $digest,
            'targets' => count($targets),
            'barrier_retained' => false,
            'object_generation' => $c['object_generation']
        ];
    }
    private function intent(int $epoch, string $token, string $digest): array {
        $c = $this->control();
        if (($c['gc_intent']['epoch'] ?? null) !== $epoch || ($c['gc_intent']['token'] ?? null) !== $token)
            throw new Conflict('Online GC identity mismatch');
        if (($c['gc_intent']['digest'] ?? null) !== $digest) throw new Conflict('GC intent mismatch');
        return $c;
    }
    /** Explicit single-target recovery. GET absence is the only success after an ambiguous DELETE. */
    public function sweepGcTarget(int $epoch, string $token, string $digest, string $id): string {
        Codec::checkId($id);
        $c = $this->intent($epoch, $token, $digest);
        $tag = $c['gc_intent']['targets'][$id] ?? null;
        if ($tag === null) throw new StorageError('Object not in GC intent');
        $key = $this->key('objects/' . $id);
        $r = $this->http->request('GET', $key);
        if ($r->status === 404) return 'already_absent';
        if ($r->status !== 200 || $r->etag() !== $tag) throw new StorageError('GC target changed; stop');
        $this->checkedObject($id, $r->body);
        // A delayed request can still run after barrier release. Permanent retirement
        // or a monotone physical generation, not this check or the ETag, prevents reuse.
        $this->intent($epoch, $token, $digest);
        $r = $this->http->conditionalObjectDelete($key, $tag);
        if ($r->status !== 204 || $r->body !== '' || $this->http->request('GET', $key)->status !== 404)
            throw new StorageError('GC DELETE unconfirmed; keep intent, explicitly reconcile');
        return 'deleted';
    }
    public function finishGcIntent(int $epoch, string $token, string $digest): void {
        $c = $this->intent($epoch, $token, $digest);
        foreach ($c['gc_intent']['targets'] as $id => $tag)
            if ($this->http->request('GET', $this->key('objects/' . $id))->status !== 404)
                throw new Conflict('GC target not confirmed absent');
        [$latest, $etag] = $this->readControl();
        if ($latest['gc_intent'] !== $c['gc_intent'] || $latest['object_generation'] !== $c['object_generation'])
            throw new Conflict('GC intent changed');
        $latest['gc_intent'] = null; // the object generation high-water mark persists
        if (!$this->writeControl($latest, $etag, true)) throw new Conflict('GC completion raced');
    }

    /** Offline GC requires external exclusion of ALL application/maintenance clients. */
    public function overlapsGcPrefix(S3Store $other): bool {
        if (!$this->http instanceof S3HttpTransport || !$other->http instanceof S3HttpTransport)
            throw new StorageError('Requires dedicated HTTP transport');
        if ($this->http->gcScope() !== $other->http->gcScope()) return false;
        return $this->prefix === $other->prefix
            || str_starts_with($this->prefix, $other->prefix . '/')
            || str_starts_with($other->prefix, $this->prefix . '/');
    }
    public function gcScope(): string {
        if (!$this->http instanceof S3HttpTransport) throw new StorageError('GC requires dedicated HTTP transport');
        return Codec::id(
            Codec::encode([
                $this->http->gcScope(),
                $this->prefix,
                $this->identityDomain(),
                $this->framedLayout,
                'v9'
            ])
        );
    }
    /** Candidate inventory is advisory; authoritative GET validates identity and ETag. */
    public function gcCandidate(string $id): array {
        $this->gcScope();
        Codec::checkId($id);
        $r = $this->http->request('GET', $this->key('objects/' . $id));
        if ($r->status !== 200) throw new StorageError('GC candidate missing or unreadable; refresh inventory');
        $this->checkedObject($id, $r->body);
        return ['id' => $id, 'etag' => $r->etag(), 'bytes' => strlen($r->body)];
    }
    /** Verified inventory of explicit roots, NOT an inventory of deletion candidates. */
    public function checkpointRoots(): array {
        $c = $this->control();
        return $this->withFreshReads(
            fn () => array_keys(
                CheckpointRoots::readReferencedManifests(
                    $c['head'],
                    $c['pins'],
                    fn ($id) => Codec::decode($this->get($id))
                )
            )
        );
    }
}

// Legacy PHP type names; native declarations above are authoritative.
