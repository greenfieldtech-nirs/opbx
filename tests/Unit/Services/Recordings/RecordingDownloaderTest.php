<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Recordings;

use App\Services\Recordings\RecordingDownloader;
use App\Services\Recordings\RecordingDownloadException;
use App\Services\Recordings\RefusedRecordingAddressException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class RecordingDownloaderTest extends TestCase
{
    private const URL = 'https://api.cloudonix.io/recordings/address-marker';

    private const TARGET = '7/recordings/1';

    /**
     * A TLS server for one request. With a body (argv 2, base64) and extra header lines (argv 3) it answers
     * with them. Without, it sends 2 MiB chunked, with no length header, and never finishes the body.
     */
    private const TLS_SERVER = <<<'PHP'
        $context = stream_context_create(['ssl' => ['local_cert' => $argv[1]]]);
        $server = stream_socket_server('tls://127.0.0.1:0', $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        echo stream_socket_get_name($server, false), "\n";
        $client = stream_socket_accept($server, 10);
        fread($client, 8192);
        if (isset($argv[2])) {
            $body = base64_decode($argv[2]);
            fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: audio/mpeg\r\n".$argv[3]."Content-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
            exit;
        }
        fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: audio/mpeg\r\nTransfer-Encoding: chunked\r\n\r\n");
        for ($i = 0; $i < 32; $i++) {
            @fwrite($client, "10000\r\n".str_repeat('a', 65536)."\r\n");
        }
        sleep(5);
        PHP;

    /** @var array<int, string> */
    private array $tempFilesBefore;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('recordings');
        Http::preventStrayRequests();
        $this->tempFilesBefore = $this->tempFiles();
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function acceptedDeliveries(): array
    {
        return [
            'first observed host, mp3' => ['https://api.cloudonix.io/r/1', 'audio/mpeg', 'mp3'],
            'second observed host, wav' => ['https://api.prod2.cloudonix.io/r/1', 'audio/x-wav', 'wav'],
        ];
    }

    #[DataProvider('acceptedDeliveries')]
    public function test_it_stores_the_file_without_sending_a_key(string $url, string $type, string $extension): void
    {
        Http::fake(['*' => Http::response('audio-bytes', 200, ['Content-Type' => $type])]);

        $file = (new RecordingDownloader)->download($url, self::TARGET);

        $this->assertSame(['extension' => $extension, 'mimeType' => $type], $file);
        $this->assertSame('audio-bytes', Storage::disk('recordings')->get(self::TARGET.'.'.$extension));
        Http::assertSent(fn (Request $request): bool => $request->url() === $url
            && ! $request->hasHeader('Authorization')
            && $request->header('Accept-Encoding') === ['identity']);
        $this->assertNoTempFileIsLeft();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedAddresses(): array
    {
        return [
            'loopback' => ['https://127.0.0.1/r/1'],
            'link-local metadata' => ['https://169.254.169.254/latest'],
            'internal name' => ['https://minio:9000/r/1'],
            'plain http' => ['http://api.cloudonix.io/r/1'],
            'other scheme' => ['file:///etc/passwd'],
            'look-alike suffix' => ['https://evilcloudonix.io/r/1'],
            'look-alike parent' => ['https://cloudonix.io.example.com/r/1'],
            'allowed host as user info' => ['https://api.cloudonix.io@example.com/r/1'],
            'password before an allowed host' => ['https://:pw@api.cloudonix.io/r/1'],
            'no host' => ['/r/1'],
            'user name before an allowed host' => ['https://someone@api.cloudonix.io/r/1'],
        ];
    }

    #[DataProvider('refusedAddresses')]
    public function test_a_refused_address_is_never_requested(string $url): void
    {
        Http::fake();

        $this->assertThrows(
            fn () => (new RecordingDownloader)->download($url, self::TARGET),
            RefusedRecordingAddressException::class,
        );

        Http::assertNothingSent();
        $this->assertNoTempFileIsLeft();
    }

    public function test_a_redirect_is_not_followed(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://example.com/r/1'])]);

        $this->assertDownloadFails('Failed to download recording: HTTP 302');

        Http::assertSentCount(1);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function lengthHeaders(): array
    {
        return [
            'with a length header' => [['Content-Length' => '20']],
            'without a length header' => [[]],
        ];
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('lengthHeaders')]
    public function test_an_oversized_file_is_not_stored(array $headers): void
    {
        config(['recordings.max_download_bytes' => 4]);
        Http::fake(['*' => Http::response('more-than-four-bytes', 200, $headers)]);

        $this->assertDownloadFails('Recording exceeds the 4 byte limit');
    }

    public function test_a_transfer_past_the_limit_is_aborted_while_it_runs(): void
    {
        config(['recordings.max_download_bytes' => 1048576]);

        // Without the abort the unfinished body would end as a ConnectionException.
        $this->withLocalServer([], fn () => $this->assertDownloadFails('Recording exceeds the 1048576 byte limit'));
    }

    public function test_the_answer_is_stored_as_received(): void
    {
        $this->withLocalServer(
            [base64_encode('audio-bytes'), "Content-Encoding: identity\r\n"],
            fn () => (new RecordingDownloader)->download(self::URL, self::TARGET),
        );

        $this->assertSame('audio-bytes', Storage::disk('recordings')->get(self::TARGET.'.mp3'));
    }

    public function test_a_compressed_answer_is_refused_without_being_unpacked(): void
    {
        config(['recordings.max_download_bytes' => 1048576]);

        // A few KiB here, 4 MiB if unpacked.
        $this->withLocalServer(
            [base64_encode(gzencode(str_repeat('a', 4194304))), "Content-Encoding: gzip\r\n"],
            fn () => $this->assertDownloadFails('Failed to download recording: compressed answer'),
        );
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function contentTypes(): array
    {
        return [
            'riff is wav' => ['RIFF-audio', 'wav', 'audio/wav'],
            'anything else is mp3' => ['ID3-audio', 'mp3', 'audio/mpeg'],
        ];
    }

    #[DataProvider('contentTypes')]
    public function test_the_type_can_follow_the_first_bytes(string $body, string $extension, string $type): void
    {
        Http::fake(['*' => Http::response($body, 200, ['Content-Type' => 'text/html'])]);

        $file = (new RecordingDownloader)->downloadByContent(self::URL, self::TARGET);

        $this->assertSame(['extension' => $extension, 'mimeType' => $type], $file);
        $this->assertSame($body, Storage::disk('recordings')->get(self::TARGET.'.'.$extension));
    }

    public function test_an_empty_answer_by_content_stores_nothing(): void
    {
        Http::fake(['*' => Http::response('')]);

        $this->assertNull((new RecordingDownloader)->downloadByContent(self::URL, self::TARGET));
        $this->assertEmpty(Storage::disk('recordings')->allFiles());
        $this->assertNoTempFileIsLeft();
    }

    public function test_a_stream_closed_by_the_disk_is_not_closed_again(): void
    {
        Http::fake(['*' => Http::response('audio-bytes')]);
        $disk = $this->createStub(FilesystemAdapter::class);
        $disk->method('put')->willReturnCallback(fn (string $path, $stream): bool => fclose($stream));
        Storage::set('recordings', $disk);

        $file = (new RecordingDownloader)->download(self::URL, self::TARGET);

        $this->assertSame('mp3', $file['extension']);
    }

    /**
     * Runs the real curl handler against TLS_SERVER instead of the real host.
     *
     * @param  array<int, string>  $arguments
     */
    private function withLocalServer(array $arguments, \Closure $run): void
    {
        $certificate = $this->selfSignedCertificate();
        $server = new Process([PHP_BINARY, '-r', self::TLS_SERVER, $certificate, ...$arguments]);
        $server->start();

        try {
            $server->waitUntil(fn (string $type, string $output): bool => str_contains($output, "\n"));
            // Without an address curl would go to the real host.
            $this->assertStringStartsWith('127.0.0.1:', $server->getOutput(), $server->getErrorOutput());
            Http::allowStrayRequests();
            Http::globalOptions([
                'verify' => false,
                'curl' => [CURLOPT_CONNECT_TO => ['api.cloudonix.io:443:'.trim($server->getOutput())]],
            ]);

            $run();
        } finally {
            $server->stop(0);
            unlink($certificate);
        }
    }

    public function test_a_disk_that_returns_false_fails_the_download(): void
    {
        Http::fake(['*' => Http::response('audio-bytes')]);
        $disk = $this->createStub(FilesystemAdapter::class);
        $disk->method('put')->willReturn(false);
        Storage::set('recordings', $disk);

        $this->assertDownloadFails('Failed to store recording');
    }

    public function test_a_connection_error_is_reduced_to_its_class_name(): void
    {
        Http::fake(['*' => Http::failedConnection('could not resolve host for '.self::URL)]);

        $this->assertDownloadFails('Failed to download recording: Illuminate\Http\Client\ConnectionException');
    }

    private function assertDownloadFails(string $message): void
    {
        try {
            (new RecordingDownloader)->download(self::URL, self::TARGET);
            $this->fail('The download must fail');
        } catch (RecordingDownloadException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('address-marker', (string) $e);
        }

        $this->assertEmpty(Storage::disk('recordings')->allFiles());
        $this->assertNoTempFileIsLeft();
    }

    private function assertNoTempFileIsLeft(): void
    {
        $this->assertSame($this->tempFilesBefore, $this->tempFiles());
    }

    /**
     * @return array<int, string>
     */
    private function tempFiles(): array
    {
        return glob(sys_get_temp_dir().'/cdr-rec-*') ?: [];
    }

    private function selfSignedCertificate(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key);
        openssl_x509_export(openssl_csr_sign($request, null, $key, 1), $certificate);
        openssl_pkey_export($key, $privateKey);

        $path = tempnam(sys_get_temp_dir(), 'test-cert-');
        file_put_contents($path, $certificate.$privateKey);

        return $path;
    }
}
