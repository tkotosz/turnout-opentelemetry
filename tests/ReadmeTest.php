<?php

declare(strict_types=1);

namespace Turnout\OpenTelemetry\Tests;

use PHPUnit\Framework\TestCase;

use function Safe\exec;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\preg_match;
use function Safe\preg_match_all;
use function Safe\preg_replace;
use function Safe\realpath;
use function Safe\tempnam;
use function Safe\unlink;

/**
 * The README's example runs, and prints what its comments on their own lines say: the first
 * ```php block starting with `<?php`, run with Composer's autoloader.
 */
final class ReadmeTest extends TestCase
{
    public function testTheExampleRunsAsShown(): void
    {
        $readme = file_get_contents(__DIR__ . '/../README.md');
        if (preg_match('/```php\n(<\?php\n.*?)```/s', $readme, $match) !== 1) {
            self::fail('no example');
        }
        self::assertArrayHasKey(1, $match);
        $code = $match[1];
        if (preg_match_all('~^\s*// (.+)$~m', $code, $expected) < 1) {
            self::fail('no output shown in a comment');
        }

        $file = tempnam(sys_get_temp_dir(), 'readme');
        $autoload = var_export(realpath(__DIR__ . '/../vendor/autoload.php'), true);
        file_put_contents($file, preg_replace('/^<\?php\n/', "<?php\nrequire $autoload;\n", $code));
        try {
            exec(sprintf('%s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($file)), $output, $status);
        } finally {
            unlink($file);
        }

        self::assertIsArray($output);
        self::assertContainsOnlyString($output);
        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame($expected[1], $output);
    }
}
