<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Port for everything non-deterministic the engine needs: wall clock, randomness, sleeping.
// Engine code never calls microtime/random_bytes/usleep directly, so a test (or another
// language implementation) can inject a deterministic Clock and obtain identical manifest bytes.
interface Clock {
    /** Wall-clock microseconds since the Unix epoch; stored in manifests and checkpoints. */
    public function nowMicros(): int;

    /** Random bytes for transaction ids; not for key material. */
    public function randomBytes(int $length): string;

    /** Uniform integer in [min, max], used for retry jitter. */
    public function randomInt(int $min, int $max): int;

    public function sleepMicros(int $microseconds): void;
}

final class SystemClock implements Clock {
    public function nowMicros(): int {
        return (int) (microtime(true) * 1000000);
    }

    public function randomBytes(int $length): string {
        return random_bytes($length);
    }

    public function randomInt(int $min, int $max): int {
        return random_int($min, $max);
    }

    public function sleepMicros(int $microseconds): void {
        usleep($microseconds);
    }
}

/** Reproducible clock: time advances by $stepMicros per read, bytes derive from a counter, sleeps are skipped. */
final class DeterministicClock implements Clock {
    private int $counter = 0;
    public int $slept = 0;

    public function __construct(private int $startMicros = 1700000000000000, private int $stepMicros = 1000) {}

    public function nowMicros(): int {
        $now = $this->startMicros;
        $this->startMicros += $this->stepMicros;
        return $now;
    }

    public function randomBytes(int $length): string {
        $out = '';
        while (strlen($out) < $length) $out .= hash('sha256', 'clock-bytes:' . $this->counter++, true);
        return substr($out, 0, $length);
    }

    public function randomInt(int $min, int $max): int {
        return $min + Bytes::u32(hash('sha256', 'clock-int:' . $this->counter++, true), 0) % ($max - $min + 1);
    }

    public function sleepMicros(int $microseconds): void {
        $this->slept += $microseconds;
    }
}
