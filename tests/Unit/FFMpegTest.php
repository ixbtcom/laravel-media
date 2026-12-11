<?php

declare(strict_types=1);

use Elegantly\Media\Enums\MediaType;
use Elegantly\Media\FFMpeg\Exceptions\FFMpegException;
use Elegantly\Media\FFMpeg\FFMpeg;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir().'/laravel-media-ffmpeg-test-'.bin2hex(random_bytes(8));
    mkdir($this->tempDir, 0755, true);
});

afterEach(function () {
    if (! isset($this->tempDir) || ! is_dir($this->tempDir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $file) {
        if ($file->isDir()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }

    rmdir($this->tempDir);
});

/**
 * Create an executable PHP stub binary that records exact OS argv without mocking Symfony Process.
 */
function createArgvStubBinary(string $dir, string $name, string $body): string
{
    $path = $dir.'/'.$name;
    $phpBinary = PHP_BINARY;
    $script = "#!{$phpBinary}\n<?php\n{$body}\n";
    file_put_contents($path, $script);
    chmod($path, 0755);

    return $path;
}

/**
 * Create a stub binary that prints JSON-encoded argv[1..] to stdout.
 */
function createEchoArgvBinary(string $dir, string $name = 'stub-ffmpeg'): string
{
    return createArgvStubBinary($dir, $name, <<<'PHP'
echo json_encode(array_slice($argv, 1), JSON_THROW_ON_ERROR) . "\n";
PHP);
}

it('passes exact arguments and prevents shell injection in FFMpeg::metadata and FFMpeg::stripMetadata', function () {
    $canary1 = $this->tempDir.'/canary-semi';
    $canary2 = $this->tempDir.'/canary-subshell';
    $canary3 = $this->tempDir.'/canary-backtick';

    $maliciousInput = "{$this->tempDir}/my 'video' \"1\"; touch {$canary1}; \$(touch {$canary2}) `touch {$canary3}`.mp4";
    $maliciousOutput = "{$this->tempDir}/out '2' \"3\" | touch {$canary1} && \$(touch {$canary2}).mp4";

    $ffmpegBin = createEchoArgvBinary($this->tempDir, 'ffmpeg-stub');
    $ffprobeBin = createArgvStubBinary($this->tempDir, 'ffprobe-stub', <<<'PHP'
$args = array_slice($argv, 1);
echo json_encode([
    'streams' => [['argv' => $args]],
    'format' => ['duration' => '12.345'],
], JSON_THROW_ON_ERROR) . "\n";
PHP);

    $ffmpeg = FFMpeg::make(ffmpeg: $ffmpegBin, ffprobe: $ffprobeBin);

    $metadata = $ffmpeg->metadata($maliciousInput);

    expect($metadata['streams'][0]['argv'])->toBe([
        '-v', 'error',
        '-show_format',
        '-show_streams',
        '-print_format', 'json',
        '-i', $maliciousInput,
    ]);

    [$code, $output] = $ffmpeg->stripMetadata($maliciousInput, $maliciousOutput);

    expect($code)->toBe(0);
    expect(json_decode(implode('', $output), true, flags: JSON_THROW_ON_ERROR))->toBe([
        '-i', $maliciousInput,
        '-map_metadata', '-1',
        '-c', 'copy',
        $maliciousOutput,
    ]);

    expect(file_exists($canary1))->toBeFalse();
    expect(file_exists($canary2))->toBeFalse();
    expect(file_exists($canary3))->toBeFalse();
});

it('passes exact arguments and prevents shell injection in Video methods', function () {
    $canary = $this->tempDir.'/canary-video';

    $maliciousInput = "{$this->tempDir}/clip 'a' \"b\"; touch {$canary}; \$(touch {$canary}) `touch {$canary}`.mp4";
    $maliciousOutput = "{$this->tempDir}/frame 'a' \"b\"; touch {$canary}.jpg";
    $maliciousTimecode = "00:00:01; touch {$canary} \$(touch {$canary})";
    $maliciousFilter = "eq=contrast=1.5\"; touch {$canary}; `touch {$canary}`";
    $maliciousPreset = "veryslow; touch {$canary}";
    $maliciousDeadline = "good \$(touch {$canary})";

    $ffmpegBin = createEchoArgvBinary($this->tempDir, 'ffmpeg-video');
    $ffprobeLog = $this->tempDir.'/ffprobe-video.log';
    $ffprobeLogExport = var_export($ffprobeLog, true);
    $ffprobeBin = createArgvStubBinary($this->tempDir, 'ffprobe-video', <<<PHP
\$args = array_slice(\$argv, 1);
file_put_contents({$ffprobeLogExport}, json_encode(\$args, JSON_THROW_ON_ERROR) . "\\n", FILE_APPEND);
if (in_array('json', \$args, true)) {
    echo json_encode([
        'streams' => [['width' => 1920, 'height' => 1080, 'side_data_list' => [['rotation' => 90]]]],
        'format' => ['duration' => '4.5'],
    ], JSON_THROW_ON_ERROR) . "\\n";
} elseif (in_array('v', \$args, true)) {
    echo "0\\n";
}
PHP);

    $video = FFMpeg::make(ffmpeg: $ffmpegBin, ffprobe: $ffprobeBin)->video();

    expect($video->dimensions($maliciousInput))->toBe([1920, 1080, 90]);
    expect($video->duration($maliciousInput))->toBe(4500.0);
    expect($video->hasVideo($maliciousInput))->toBeTrue();
    expect($video->hasAudio($maliciousInput))->toBeFalse();

    $ffprobeCalls = array_map(
        static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        file($ffprobeLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
    );

    expect($ffprobeCalls[0])->toBe([
        '-v', 'error',
        '-select_streams', 'v:0',
        '-show_format',
        '-show_streams',
        '-print_format', 'json',
        '-i', $maliciousInput,
    ]);
    expect($ffprobeCalls[2])->toBe([
        '-v', 'error',
        '-select_streams', 'v',
        '-show_entries', 'stream=index',
        '-of', 'csv=p=0',
        '-i', $maliciousInput,
    ]);
    expect($ffprobeCalls[3])->toBe([
        '-v', 'error',
        '-select_streams', 'a',
        '-show_entries', 'stream=index',
        '-of', 'csv=p=0',
        '-i', $maliciousInput,
    ]);

    [, $frameOut] = $video->frame(
        input: $maliciousInput,
        output: $maliciousOutput,
        timecode: $maliciousTimecode,
        width: 640,
        height: 360,
        filters: [$maliciousFilter],
    );

    expect(json_decode(implode('', $frameOut), true, flags: JSON_THROW_ON_ERROR))->toBe([
        '-ss', $maliciousTimecode,
        '-i', $maliciousInput,
        '-vframes', '1',
        '-vf', "{$maliciousFilter},format=yuv420p,scale=640:360",
        $maliciousOutput,
    ]);

    [, $mp4Out] = $video->mp4(
        input: $maliciousInput,
        output: $maliciousOutput,
        width: 1280,
        height: 720,
        fps: 30,
        crf: 23,
        preset: $maliciousPreset,
    );

    expect(json_decode(implode('', $mp4Out), true, flags: JSON_THROW_ON_ERROR))->toBe([
        '-i', $maliciousInput,
        '-vf', 'format=yuv420p,scale=1280:720,fps=fps=min(30\,source_fps)',
        '-c:v', 'libx264',
        '-crf', '23',
        '-preset', $maliciousPreset,
        '-pix_fmt', 'yuv420p',
        '-c:a', 'aac',
        '-b:a', '128k',
        '-movflags', '+faststart',
        $maliciousOutput,
    ]);

    [, $webmOut] = $video->webm(
        input: $maliciousInput,
        output: $maliciousOutput,
        width: 1280,
        height: null,
        fps: 24,
        crf: 30,
        deadline: $maliciousDeadline,
        cpuUsed: 4,
    );

    expect(json_decode(implode('', $webmOut), true, flags: JSON_THROW_ON_ERROR))->toBe([
        '-i', $maliciousInput,
        '-vf', 'scale=1280:-2,fps=fps=min(24\,source_fps)',
        '-c:v', 'libvpx-vp9',
        '-crf', '30',
        '-b:v', '0',
        '-row-mt', '1',
        '-deadline', $maliciousDeadline,
        '-cpu-used', '4',
        '-c:a', 'libopus',
        '-b:a', '96k',
        '-movflags', '+faststart',
        $maliciousOutput,
    ]);

    expect(file_exists($canary))->toBeFalse();
});

it('passes exact arguments and prevents shell injection in Audio methods', function () {
    $canary = $this->tempDir.'/canary-audio';

    $maliciousInput = "{$this->tempDir}/song '1' \"2\"; touch {$canary}; \$(touch {$canary}) `touch {$canary}`.mp3";
    $maliciousMp3 = "{$this->tempDir}/out '1'; touch {$canary}.mp3";
    $maliciousWav = "{$this->tempDir}/out '2' \$(touch {$canary}).wav";
    $maliciousAac = "{$this->tempDir}/out `touch {$canary}`.aac";
    $maliciousBitrate = "128k; touch {$canary}";

    $ffmpegBin = createEchoArgvBinary($this->tempDir, 'ffmpeg-audio');
    $ffprobeBin = createArgvStubBinary($this->tempDir, 'ffprobe-audio', <<<'PHP'
$args = array_slice($argv, 1);
echo json_encode([
    'streams' => [['duration' => '3.25', 'argv' => $args]],
    'format' => [],
], JSON_THROW_ON_ERROR) . "\n";
PHP);

    $audio = FFMpeg::make(ffmpeg: $ffmpegBin, ffprobe: $ffprobeBin)->audio();

    $metadata = $audio->metadata($maliciousInput);
    expect($metadata['streams'][0]['argv'])->toBe([
        '-v', 'error',
        '-select_streams', 'a:0',
        '-show_format',
        '-show_streams',
        '-print_format', 'json',
        '-i', $maliciousInput,
    ]);

    expect($audio->duration($maliciousInput))->toBe(3250.0);

    [, $mp3Out] = $audio->mp3($maliciousInput, $maliciousMp3);
    expect(json_decode(implode('', $mp3Out), true, flags: JSON_THROW_ON_ERROR))->toBe([
        '-i', $maliciousInput,
        '-vn',
        '-acodec', 'libmp3lame',
        '-b:a', '128k',
        $maliciousMp3,
    ]);

    [, $wavOut] = $audio->wav($maliciousInput, $maliciousWav);
    expect(json_decode(implode('', $wavOut), true, flags: JSON_THROW_ON_ERROR))->toBe([
        '-i', $maliciousInput,
        '-vn',
        '-acodec', 'pcm_s16le',
        '-ar', '44100',
        '-ac', '2',
        $maliciousWav,
    ]);

    [, $aacOut] = $audio->aac($maliciousInput, $maliciousAac, $maliciousBitrate, 1);
    expect(json_decode(implode('', $aacOut), true, flags: JSON_THROW_ON_ERROR))->toBe([
        '-i', $maliciousInput,
        '-vn',
        '-c:a', 'aac',
        '-b:a', $maliciousBitrate,
        '-ac', '1',
        $maliciousAac,
    ]);

    [, $saveMp3Out] = $audio->save($maliciousInput, $maliciousMp3);
    expect(json_decode(implode('', $saveMp3Out), true, flags: JSON_THROW_ON_ERROR))->toBe([
        '-i', $maliciousInput,
        '-vn',
        '-acodec', 'libmp3lame',
        '-b:a', '128k',
        $maliciousMp3,
    ]);

    expect(file_exists($canary))->toBeFalse();
});

it('prevents shell injection through MediaType::tryFromStreams', function () {
    $canaryName = 'laravel-media-canary-'.bin2hex(random_bytes(6));
    $maliciousVideoPath = "{$this->tempDir}/clip '1' \"2\"; touch {$canaryName}; \$(touch {$canaryName}) `touch {$canaryName}`.mp4";

    copy($this->getTestFile('videos/horizontal.mp4'), $maliciousVideoPath);

    $capturedLog = $this->tempDir.'/mediatype-argv.log';
    $capturedLogExport = var_export($capturedLog, true);
    $ffprobeBin = createArgvStubBinary($this->tempDir, 'ffprobe-mediatype', <<<PHP
\$args = array_slice(\$argv, 1);
file_put_contents({$capturedLogExport}, json_encode(\$args, JSON_THROW_ON_ERROR) . "\\n", FILE_APPEND);
if (in_array('v', \$args, true)) {
    echo "0\\n";
}
PHP);

    config()->set('media.ffmpeg.ffprobe_binaries', $ffprobeBin);

    try {
        expect(MediaType::tryFromStreams($maliciousVideoPath))->toBe(MediaType::Video);
        expect(file_exists($canaryName))->toBeFalse();
    } finally {
        @unlink($canaryName);
    }

    $calls = array_map(
        static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        file($capturedLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
    );

    expect($calls[0])->toBe([
        '-v', 'error',
        '-select_streams', 'v',
        '-show_entries', 'stream=index',
        '-of', 'csv=p=0',
        '-i', $maliciousVideoPath,
    ]);
});

it('keeps legacy string command compatibility without invoking a shell', function () {
    $canary = $this->tempDir.'/canary-legacy';
    $ffmpegBin = createEchoArgvBinary($this->tempDir, 'ffmpeg-legacy');

    $ffmpeg = FFMpeg::make(ffmpeg: $ffmpegBin, ffprobe: $ffmpegBin);

    [, $quotedOut] = $ffmpeg->ffmpeg('-i "/tmp/my file.mp4" -vf "format=yuv420p,fps=fps=min(30\,source_fps)" \'/tmp/out file.mp4\'');
    expect(json_decode(implode('', $quotedOut), true, flags: JSON_THROW_ON_ERROR))->toBe([
        '-i', '/tmp/my file.mp4',
        '-vf', 'format=yuv420p,fps=fps=min(30\,source_fps)',
        '/tmp/out file.mp4',
    ]);

    [, $injectedOut] = $ffmpeg->ffprobe("-v error /tmp/a; touch {$canary} \$(touch {$canary}) `touch {$canary}`");
    expect(json_decode(implode('', $injectedOut), true, flags: JSON_THROW_ON_ERROR))->toBe([
        '-v', 'error', '/tmp/a;', 'touch', $canary, '$(touch', "{$canary})", '`touch', "{$canary}`",
    ]);

    expect(fn () => $ffmpeg->ffmpeg('-i "unterminated'))
        ->toThrow(FFMpegException::class, 'unterminated quote');

    expect(file_exists($canary))->toBeFalse();
});

it('handles leading-dash filenames safely in ffprobe and Video::thumbnail', function () {
    $ffmpegBin = createEchoArgvBinary($this->tempDir, 'ffmpeg-dash');
    $ffprobeBin = createArgvStubBinary($this->tempDir, 'ffprobe-dash', <<<'PHP'
echo json_encode(['streams' => [['argv' => array_slice($argv, 1)]], 'format' => []], JSON_THROW_ON_ERROR) . "\n";
PHP);

    $video = FFMpeg::make(ffmpeg: $ffmpegBin, ffprobe: $ffprobeBin)->video();

    $metadata = $video->metadata('-evil.mp4');
    expect($metadata['streams'][0]['argv'])->toBe([
        '-v', 'error',
        '-select_streams', 'v:0',
        '-show_format',
        '-show_streams',
        '-print_format', 'json',
        '-i', '-evil.mp4',
    ]);

    [, $thumbOut] = $video->thumbnail(
        input: '-evil.mp4',
        output: '/tmp/thumb.jpg',
        frames: 45,
        timecode: 1.5,
        width: 320,
    );

    expect(json_decode(implode('', $thumbOut), true, flags: JSON_THROW_ON_ERROR))->toBe([
        '-ss', '1.5',
        '-i', '-evil.mp4',
        '-vframes', '1',
        '-vf', 'thumbnail=45,format=yuv420p,scale=320:-2',
        '/tmp/thumb.jpg',
    ]);
});

it('merges stdout and stderr lines, logs to configured channel, and throws FFMpegException on non-zero exit', function () {
    $mixedBin = createArgvStubBinary($this->tempDir, 'ffmpeg-mixed', <<<'PHP'
fwrite(STDOUT, "stdout line 1\n");
fwrite(STDERR, "stderr line 2\n");
PHP);

    $failingBin = createArgvStubBinary($this->tempDir, 'ffmpeg-fail', <<<'PHP'
fwrite(STDERR, "fatal decode error\n");
exit(42);
PHP);

    Log::shouldReceive('channel')
        ->once()
        ->with('ffmpeg')
        ->andReturnSelf();
    Log::shouldReceive('info')
        ->once()
        ->withArgs(static fn (string $message): bool => str_starts_with($message, 'ffmpeg: '));

    $ffmpeg = FFMpeg::make(ffmpeg: $mixedBin, ffprobe: $failingBin, logChannel: 'ffmpeg');

    [$code, $output] = $ffmpeg->ffmpeg(['-version']);
    expect($code)->toBe(0);
    expect($output)->toContain('stdout line 1');
    expect($output)->toContain('stderr line 2');

    expect($ffmpeg->video()->logChannel)->toBe('ffmpeg');
    expect($ffmpeg->audio()->logChannel)->toBe('ffmpeg');

    $failing = FFMpeg::make(ffmpeg: $failingBin, ffprobe: $failingBin);

    expect(fn () => $failing->ffmpeg(['-i', 'missing.mp4']))
        ->toThrow(FFMpegException::class, 'Error 42 Executing ffmpeg:')
        ->toThrow(FFMpegException::class, 'fatal decode error');
});

it('disables Symfony default 60s timeout unless configured and wraps process timeouts in FFMpegException', function () {
    $echoBin = createEchoArgvBinary($this->tempDir, 'ffmpeg-default-timeout');
    $defaultFfmpeg = new class($echoBin, $echoBin) extends FFMpeg
    {
        public ?float $capturedTimeout = -1.0;

        protected function createProcess(array $command): Process
        {
            $process = parent::createProcess($command);
            $this->capturedTimeout = $process->getTimeout();

            return $process;
        }
    };

    $defaultFfmpeg->ffmpeg(['-version']);

    expect($defaultFfmpeg->timeout)->toBeNull();
    expect($defaultFfmpeg->capturedTimeout)->toBeNull();
    expect($defaultFfmpeg->video()->timeout)->toBeNull();
    expect($defaultFfmpeg->audio()->timeout)->toBeNull();

    $slowBin = createArgvStubBinary($this->tempDir, 'ffmpeg-slow', <<<'PHP'
sleep(5);
PHP);

    $timedFfmpeg = FFMpeg::make(ffmpeg: $slowBin, ffprobe: $slowBin, timeout: 0.1);
    expect($timedFfmpeg->video()->timeout)->toBe(0.1);
    expect($timedFfmpeg->audio()->timeout)->toBe(0.1);

    try {
        $timedFfmpeg->ffmpeg(['-i', 'input.mp4']);
        $this->fail('Expected FFMpegException on process timeout');
    } catch (FFMpegException $exception) {
        expect($exception->getCode())->toBe(500);
        expect($exception->getPrevious())->toBeInstanceOf(ProcessTimedOutException::class);
    }

    config()->set('media.ffmpeg.timeout', 120);
    expect(FFMpeg::make()->timeout)->toBe(120.0);
});

it('handles filenames with spaces and shell metacharacters with real ffprobe when available', function () {
    $finder = new ExecutableFinder;
    if ($finder->find('ffprobe') === null) {
        $this->markTestSkipped('ffprobe binary is not installed in this environment');
    }

    $canaryName = 'laravel-media-real-canary-'.bin2hex(random_bytes(6));
    $trickyPath = "{$this->tempDir}/video 'quote' \"dquote\"; touch {$canaryName}; \$(touch {$canaryName}) `touch {$canaryName}`.mp4";

    copy($this->getTestFile('videos/horizontal.mp4'), $trickyPath);

    $video = FFMpeg::make()->video();

    try {
        expect($video->hasVideo($trickyPath))->toBeTrue();
        expect($video->dimensions($trickyPath))->toBe([1280, 720, 0]);
        expect(MediaType::tryFromStreams($trickyPath))->toBe(MediaType::Video);
        expect(file_exists($canaryName))->toBeFalse();
    } finally {
        @unlink($canaryName);
    }
});
