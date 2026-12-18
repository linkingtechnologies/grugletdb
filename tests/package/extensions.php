<?php
// SPDX-License-Identifier: LGPL-3.0-only
/** The runtime must not call functions of extensions that composer.json does not require: the CLI run with
 *  `php -n` on Linux distributions loads neither mbstring nor ctype. This reads the source, so it finds the
 *  calls whatever the running PHP has compiled in. */
declare(strict_types=1);
$root = dirname(__DIR__, 2);
$optional = '/\A(mb_|ctype_|iconv|posix_|simplexml_|grapheme_|normalizer_|bc|gmp_|token_get_all)/';
$allowed = ['drivers/adodb/SchemaXml.php' => ['simplexml_load_string']]; // behind function_exists()
$calls = [];
$defined = [];
$files = 0;
foreach (['src', 'bin', 'drivers', 'examples'] as $top) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$top", FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        $code = file_get_contents($file->getPathname());
        if (!str_ends_with($path, '.php') && !str_contains(substr($code, 0, 200), '<?php')) continue;
        $files++;
        preg_match_all('/(?<![\w>$:])\\\\?([a-z_][a-z0-9_]*)\s*\(/i', $code, $m);
        preg_match_all('/\bfunction\s+&?([a-z_][a-z0-9_]*)/i', $code, $own);
        $defined = array_merge($defined, array_map('strtolower', $own[1]));
        foreach (array_unique(array_map('strtolower', $m[1])) as $name)
            if (preg_match($optional, $name) && !in_array($name, $allowed[$path] ?? [], true)) $calls[] = [$path, $name];
    }
}
$problems = [];
foreach ($calls as [$path, $name])
    if (!in_array($name, $defined, true)) $problems[] = "$path calls $name()";
foreach ($problems as $p) echo "FAIL $p\n";
echo $problems ? '' : "PASS no optional PHP extension needed by $files runtime files\n";
exit($problems ? 1 : 0);
