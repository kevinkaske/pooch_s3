<?php
declare(strict_types=1);

namespace PoochS3\Tests;

use RuntimeException;

/** Starts tests/fake-s3/server.php with PHP's built-in server, and stops it. */
final class FakeS3
{
	public const BUCKET = 'test-bucket';
	public const ACCESS_KEY = 'TESTACCESSKEY';
	public const SECRET_KEY = 'test-secret-key/with+symbols';

	/** @var resource */
	private $process;
	public readonly string $endpoint;
	public readonly string $dir;

	public function __construct()
	{
		$this->dir = sys_get_temp_dir().'/pooch_s3_test_'.bin2hex(random_bytes(6));
		mkdir($this->dir);
		$probe = stream_socket_server('tcp://127.0.0.1:0');
		$address = stream_socket_get_name($probe, false);
		fclose($probe);
		$this->endpoint = 'http://'.$address;

		$env = getenv() + [
			'FAKE_S3_DIR' => $this->dir,
			'FAKE_S3_BUCKET' => self::BUCKET,
			'FAKE_S3_ACCESS_KEY' => self::ACCESS_KEY,
			'FAKE_S3_SECRET_KEY' => self::SECRET_KEY,
			'FAKE_S3_REGION' => 'auto',
		];
		$this->process = proc_open([PHP_BINARY, '-S', $address, __DIR__.'/fake-s3/server.php'],
			[0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
		for ($i = 0; $i < 100; $i++) {
			$socket = @stream_socket_client('tcp://'.$address, $errno, $error, 0.1);
			if ($socket !== false) {
				fclose($socket);
				return;
			}
			usleep(50000);
		}
		throw new RuntimeException('The fake S3 server did not start.');
	}

	/** $config['s3'] pointing at this server */
	public function settings(array $overrides = []): array
	{
		return $overrides + [
			'endpoint' => $this->endpoint,
			'region' => 'auto',
			'bucket' => self::BUCKET,
			'access_key' => self::ACCESS_KEY,
			'secret_key' => self::SECRET_KEY,
		];
	}

	public function stop(): void
	{
		proc_terminate($this->process);
		proc_close($this->process);
		foreach (glob($this->dir.'/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->dir);
	}

	/**
	 * A plain HTTP request, as a browser would send it.
	 *
	 * @param array<string,string> $headers
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	public static function request(string $method, string $url, array $headers = [], ?string $body = null): array
	{
		$responseHeaders = [];
		$lines = ['Expect:'];
		foreach ($headers as $name => $value) {
			$lines[] = $name.': '.$value;
		}
		$curl = curl_init($url);
		curl_setopt_array($curl, [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_HTTPHEADER => $lines,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
				$parts = explode(':', $line, 2);
				if (count($parts) === 2) {
					$responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
				}
				return strlen($line);
			},
		]);
		if ($body !== null) {
			curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
		}
		$responseBody = (string) curl_exec($curl);
		return ['status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => $responseHeaders, 'body' => $responseBody];
	}
}
