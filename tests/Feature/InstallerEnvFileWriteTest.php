<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Install\InstallerController;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The installer writes .env to a temporary file next to it and renames it
 * into place, so an interrupted or failed write never leaves a truncated
 * .env behind.
 */
final class InstallerEnvFileWriteTest extends TestCase
{
    private string $directory;

    private string $envFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('app/testing-env-write-'.uniqid());
        File::ensureDirectoryExists($this->directory);
        $this->envFile = $this->directory.'/.env';
        file_put_contents($this->envFile, "APP_NAME=Inventoros\nAPP_DEBUG=true\n");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    private function writer(bool $failTempWrites = false): InstallerController
    {
        return new class($this->envFile, $failTempWrites) extends InstallerController
        {
            public function __construct(private string $testEnvFile, private bool $failTempWrites) {}

            protected function envFilePath(): string
            {
                return $this->testEnvFile;
            }

            protected function putContents(string $path, string $content, int $flags = 0): bool
            {
                if ($this->failTempWrites && str_ends_with($path, '.tmp')) {
                    file_put_contents($path, substr($content, 0, 5));

                    return false;
                }

                return parent::putContents($path, $content, $flags);
            }

            /** @param  array<string, string>  $data */
            public function write(array $data): void
            {
                $this->updateEnvFile($data);
            }
        };
    }

    public function test_values_are_written(): void
    {
        $this->writer()->write(['APP_DEBUG' => 'false', 'INVENTOROS_INSTALLED' => 'true']);

        $env = (string) file_get_contents($this->envFile);
        $this->assertMatchesRegularExpression('/^APP_DEBUG="false"$/m', $env);
        $this->assertMatchesRegularExpression('/^INVENTOROS_INSTALLED="true"$/m', $env);
        $this->assertStringStartsWith("APP_NAME=Inventoros\n", $env);
        $this->assertSame(['.env'], array_map('basename', File::allFiles($this->directory, true)));
    }

    public function test_a_failed_temporary_write_leaves_the_original_intact(): void
    {
        try {
            $this->writer(failTempWrites: true)->write(['APP_DEBUG' => 'false']);
            $this->fail('A failed write must be reported.');
        } catch (\RuntimeException) {
        }

        $this->assertSame("APP_NAME=Inventoros\nAPP_DEBUG=true\n", file_get_contents($this->envFile));
        $this->assertSame(['.env'], array_map('basename', File::allFiles($this->directory, true)));
    }

    public function test_a_missing_file_is_reported(): void
    {
        unlink($this->envFile);

        $this->expectException(\RuntimeException::class);
        $this->writer()->write(['APP_DEBUG' => 'false']);
    }

    public function test_a_symlinked_env_file_keeps_its_link(): void
    {
        $target = $this->directory.'/shared.env';
        rename($this->envFile, $target);
        if (! @symlink($target, $this->envFile)) {
            $this->markTestSkipped('Symbolic links cannot be created here.');
        }

        $this->writer()->write(['APP_DEBUG' => 'false']);

        $this->assertTrue(is_link($this->envFile));
        $this->assertMatchesRegularExpression('/^APP_DEBUG="false"$/m', (string) file_get_contents($target));
    }
}
