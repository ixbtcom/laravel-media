<?php

declare(strict_types=1);

namespace Elegantly\Media\FFMpeg;

use Elegantly\Media\FFMpeg\Exceptions\FFMpegException;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\Process\Process;

class FFMpeg
{
    public string $ffmpeg;

    public string $ffprobe;

    public ?string $logChannel = null;

    public ?float $timeout = null;

    final public function __construct(
        ?string $ffmpeg = null,
        ?string $ffprobe = null,
        ?string $logChannel = null,
        ?float $timeout = null,
    ) {
        // @phpstan-ignore-next-line
        $this->ffmpeg = $ffmpeg ?? config('media.ffmpeg.ffmpeg_binaries');

        // @phpstan-ignore-next-line
        $this->ffprobe = $ffprobe ?? config('media.ffmpeg.ffprobe_binaries');

        // @phpstan-ignore-next-line
        $this->logChannel = $logChannel ?: config('media.ffmpeg.log_channel');

        $configuredTimeout = config('media.ffmpeg.timeout');
        $this->timeout = $timeout ?? (is_numeric($configuredTimeout) ? (float) $configuredTimeout : null);
    }

    public static function make(
        ?string $ffmpeg = null,
        ?string $ffprobe = null,
        ?string $logChannel = null,
        ?float $timeout = null,
    ): static {
        return new static($ffmpeg, $ffprobe, $logChannel, $timeout);
    }

    public function video(): Video
    {
        return new Video($this->ffmpeg, $this->ffprobe, $this->logChannel, $this->timeout);
    }

    public function audio(): Audio
    {
        return new Audio($this->ffmpeg, $this->ffprobe, $this->logChannel, $this->timeout);
    }

    /**
     * @return array{
     *  streams: array<int, mixed>,
     *  format: array<string, mixed>
     * }
     */
    public function metadata(string $input): array
    {
        [$code, $output] = $this->ffprobe([
            '-v', 'error',
            '-show_format',
            '-show_streams',
            '-print_format', 'json',
            '-i', $input,
        ]);

        $metadata = json_decode(implode('', $output), true);

        // @phpstan-ignore-next-line
        return is_array($metadata) ? $metadata : [];
    }

    /**
     * @return array{0: int, 1: string[]}
     */
    public function stripMetadata(
        string $input,
        string $output,
    ): array {
        return $this->ffmpeg([
            '-i', $input,
            '-map_metadata', '-1',
            '-c', 'copy',
            $output,
        ]);
    }

    /**
     * @param  array<int, string>|string  $command
     * @return array{0: int, 1: string[]}
     */
    protected function execute(array|string $command, bool $throw = true): array
    {
        $arguments = is_array($command)
            ? array_values($command)
            : $this->parseCommandArguments($command);

        if ($arguments === []) {
            throw new FFMpegException('Error Executing ffmpeg: empty command', 500);
        }

        $process = $this->createProcess($arguments);
        $commandLine = $process->getCommandLine();

        if ($this->logChannel) {
            Log::channel($this->logChannel)->info("ffmpeg: {$commandLine}");
        }

        $buffer = '';

        try {
            $code = $process->run(static function (string $type, string $data) use (&$buffer): void {
                $buffer .= $data;
            });
        } catch (ProcessExceptionInterface $exception) {
            $output = $this->splitOutput($buffer);

            if (! $throw) {
                return [$process->getExitCode() ?? 1, $output];
            }

            throw new FFMpegException(implode("\n", [
                "Error Executing ffmpeg: {$commandLine}",
                $exception->getMessage(),
                ...$output,
            ]), 500, $exception);
        }

        $output = $this->splitOutput($buffer);

        if ($throw && $code !== 0) {
            throw new FFMpegException(implode("\n", [
                "Error {$code} Executing ffmpeg: {$commandLine}",
                ...$output,
            ]), 500);
        }

        return [$code, $output];
    }

    /**
     * @param  array<int, string>|string  $command
     * @return array{0: int, 1: string[]}
     */
    public function ffmpeg(array|string $command): array
    {
        return $this->execute([
            $this->ffmpeg,
            ...(is_array($command) ? array_values($command) : $this->parseCommandArguments($command)),
        ]);
    }

    /**
     * @param  array<int, string>|string  $command
     * @return array{0: int, 1: string[]}
     */
    public function ffprobe(array|string $command): array
    {
        return $this->execute([
            $this->ffprobe,
            ...(is_array($command) ? array_values($command) : $this->parseCommandArguments($command)),
        ]);
    }

    /**
     * @param  list<string>  $command
     */
    protected function createProcess(array $command): Process
    {
        $process = new Process($command);
        $process->setTimeout($this->timeout);

        return $process;
    }

    /**
     * Parse a legacy command string into an argument list without invoking a shell.
     *
     * @return list<string>
     */
    protected function parseCommandArguments(string $command): array
    {
        $arguments = [];
        $current = '';
        $hasToken = false;
        $quote = null;
        $length = strlen($command);

        for ($i = 0; $i < $length; $i++) {
            $char = $command[$i];

            if ($quote === "'") {
                if ($char === "'") {
                    $quote = null;
                } else {
                    $current .= $char;
                }

                continue;
            }

            if ($quote === '"') {
                if ($char === '"') {
                    $quote = null;
                } elseif ($char === '\\' && $i + 1 < $length && in_array($command[$i + 1], ['"', '\\'], true)) {
                    $current .= $command[++$i];
                } else {
                    $current .= $char;
                }

                continue;
            }

            if ($char === "'" || $char === '"') {
                $quote = $char;
                $hasToken = true;

                continue;
            }

            if ($char === '\\' && $i + 1 < $length) {
                $current .= $command[++$i];
                $hasToken = true;

                continue;
            }

            if (ctype_space($char)) {
                if ($hasToken) {
                    $arguments[] = $current;
                    $current = '';
                    $hasToken = false;
                }

                continue;
            }

            $current .= $char;
            $hasToken = true;
        }

        if ($quote !== null) {
            throw new FFMpegException('Error parsing ffmpeg command: unterminated quote', 500);
        }

        if ($hasToken) {
            $arguments[] = $current;
        }

        return $arguments;
    }

    /**
     * Split process output into lines matching exec() semantics.
     *
     * @return list<string>
     */
    protected function splitOutput(string $buffer): array
    {
        if ($buffer === '') {
            return [];
        }

        $trimmed = preg_replace('/(?:\r\n|\n|\r)\z/', '', $buffer) ?? $buffer;
        $lines = preg_split('/\r\n|\n|\r/', $trimmed);

        return is_array($lines) ? $lines : [];
    }

    /**
     * The 'null' filter is an identity filter.
     */
    protected function getScale(?int $width = null, ?int $height = null): string
    {
        if ($width && $height) {
            return "scale={$width}:{$height}";
        }

        if ($width) {
            return "scale={$width}:-2";
        }

        if ($height) {
            return "scale=-2:{$height}";
        }

        return 'null';
    }
}
