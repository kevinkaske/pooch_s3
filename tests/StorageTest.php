<?php
declare(strict_types=1);

namespace PoochS3\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PoochS3\AlreadyExists;
use PoochS3\NotFound;
use PoochS3\Refused;
use PoochS3\Storage;
use PoochS3\StorageException;

/** Storage against the fake S3 server, which checks every signature the way S3 does. */
final class StorageTest extends TestCase
{
	private static FakeS3 $s3;

	public static function setUpBeforeClass(): void
	{
		self::$s3 = new FakeS3();
	}

	public static function tearDownAfterClass(): void
	{
		self::$s3->stop();
	}

	private static function storage(array $overrides = [], ?int $now = null): Storage
	{
		return new Storage(self::$s3->settings($overrides), $now === null ? null : static fn (): int => $now);
	}

	public function testNotConfigured(): void
	{
		$this->expectException(StorageException::class);
		new Storage([]);
	}

	public function testFromConfigReadsTheAppsConfig(): void
	{
		$GLOBALS['config'] = ['s3' => self::$s3->settings()];
		self::assertSame(FakeS3::BUCKET, Storage::fromConfig()->settings()['bucket']);
		self::assertArrayNotHasKey('secret_key', Storage::fromConfig()->settings());
		unset($GLOBALS['config']);
	}

	public function testPutGetInfoDelete(): void
	{
		$storage = self::storage();
		$file = $storage->put('%PDF-1.7 hello', 'application/pdf');
		self::assertMatchesRegularExpression('#^files/\d{4}/\d{2}/[0-9a-f]{32}$#', $file->key);
		self::assertSame(14, $file->size);
		self::assertSame(md5('%PDF-1.7 hello'), $file->etag);

		self::assertSame('%PDF-1.7 hello', $storage->get($file->key));
		$info = $storage->info($file->key);
		self::assertSame(14, $info->size);
		self::assertSame('application/pdf', $info->type);
		self::assertNotNull($info->lastModified);

		$storage->delete($file->key);
		self::assertFalse($storage->exists($file->key));
		self::assertNull($storage->info($file->key));
		$storage->delete($file->key); // deleting nothing isn't an error
		$this->expectException(NotFound::class);
		$storage->get($file->key);
	}

	public function testWritesNeverReplaceAFile(): void
	{
		$storage = self::storage();
		$storage->put('first', 'text/plain', 'files/reports/2027.txt');
		try {
			$storage->put('second', 'text/plain', 'files/reports/2027.txt');
			self::fail('replaced a file');
		} catch (AlreadyExists $e) {
			self::assertSame(412, $e->status);
		}
		$path = tempnam(sys_get_temp_dir(), 'pooch_s3');
		file_put_contents($path, 'third');
		try {
			$storage->putFile($path, 'text/plain', 'files/reports/2027.txt');
			self::fail('replaced a file from disk');
		} catch (AlreadyExists) {
			self::assertSame('first', $storage->get('files/reports/2027.txt'));
		} finally {
			unlink($path);
		}
	}

	public function testPutFileStreamsLargeFiles(): void
	{
		$path = tempnam(sys_get_temp_dir(), 'pooch_s3');
		$bytes = random_bytes(3 * 1024 * 1024 + 7);
		file_put_contents($path, $bytes);
		$file = self::storage()->putFile($path, 'application/octet-stream');
		unlink($path);
		self::assertSame(strlen($bytes), $file->size);
		self::assertSame(hash('sha256', $bytes), hash('sha256', self::storage()->get($file->key)));
	}

	public function testKeysOutsideThePrefixAreRefused(): void
	{
		$storage = self::storage();
		foreach (['other/a', 'files/../other/a', '/files/a'] as $key) {
			foreach (['link', 'get', 'info', 'delete'] as $method) {
				try {
					$storage->$method($key);
					self::fail($method.' accepted '.$key);
				} catch (InvalidArgumentException) {
					self::assertTrue(true);
				}
			}
			try {
				$storage->put('x', 'text/plain', $key);
				self::fail('put accepted '.$key);
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	public function testLinksWorkUntilTheyExpire(): void
	{
		$storage = self::storage();
		$file = $storage->put('<script>alert(1)</script>', 'text/html');

		$response = FakeS3::request('GET', $storage->link($file->key, ['filename' => 'page.html']));
		self::assertSame(200, $response['status']);
		self::assertSame('<script>alert(1)</script>', $response['body']);
		self::assertSame('attachment; filename="page.html"; filename*=UTF-8\'\'page.html', $response['headers']['content-disposition']);

		// HTML can't be shown inline, even when asked: it's downloaded
		$response = FakeS3::request('GET', $storage->link($file->key, ['inline' => true, 'type' => 'text/html']));
		self::assertSame('attachment', $response['headers']['content-disposition']);

		// A link made 10 minutes ago that lasted 5 minutes is refused
		$old = self::storage([], time() - 600)->link($file->key, ['ttl' => 300]);
		self::assertSame(403, FakeS3::request('GET', $old)['status']);

		// So is a link changed to point at another file, or to download differently
		$link = $storage->link($file->key);
		$other = $storage->put('secret', 'text/plain');
		self::assertSame(403, FakeS3::request('GET', str_replace($file->key, $other->key, $link))['status']);
		self::assertSame(403, FakeS3::request('GET', str_replace('attachment', 'inline', $link))['status']);
		self::assertSame(403, FakeS3::request('PUT', $link, [], 'replaced')['status']);
		self::assertSame(403, FakeS3::request('DELETE', $link)['status']);

		// The bucket is private: no link, no file
		self::assertSame(403, FakeS3::request('GET', self::$s3->endpoint.'/'.FakeS3::BUCKET.'/'.$file->key)['status']);
	}

	public function testInlineLinksForSafeTypes(): void
	{
		$storage = self::storage();
		$file = $storage->put("\x89PNG", 'image/png');
		$response = FakeS3::request('GET', $storage->link($file->key, ['inline' => true, 'type' => 'image/png', 'filename' => 'cat.png']));
		self::assertSame('inline; filename="cat.png"; filename*=UTF-8\'\'cat.png', $response['headers']['content-disposition']);
		self::assertSame('image/png', $response['headers']['content-type']);
		$this->expectException(InvalidArgumentException::class);
		$storage->link($file->key, ['ttl' => 604801]);
	}

	public function testBrowserUploadWorksOnce(): void
	{
		$storage = self::storage();
		$upload = $storage->prepareUpload('image/png', 9, 'user-7');
		$data = $upload->toArray();
		self::assertSame('PUT', $data['method']);
		self::assertSame(['Content-Type' => 'image/png', 'If-None-Match' => '*'], $data['headers']);

		// Not uploaded yet
		try {
			$storage->confirmUpload($data['token'], 'user-7');
			self::fail('confirmed a missing upload');
		} catch (Refused) {
			self::assertTrue(true);
		}

		self::assertSame(200, FakeS3::request('PUT', $data['url'], $data['headers'], 'png bytes')['status']);
		$file = $storage->confirmUpload($data['token'], 'user-7');
		self::assertSame($upload->key, $file->key);
		self::assertSame(9, $file->size);
		self::assertSame('image/png', $file->type);

		// The link can't be used again, so the file can't be replaced
		self::assertSame(412, FakeS3::request('PUT', $data['url'], $data['headers'], 'new bytes')['status']);
		self::assertSame('png bytes', $storage->get($file->key));
	}

	public function testUploadLinkOnlyAcceptsWhatWasApproved(): void
	{
		$storage = self::storage();
		$upload = $storage->prepareUpload('application/pdf', 5)->toArray();
		$headers = $upload['headers'];
		$attempts = [
			'a bigger file' => [$headers, '123456'],
			'a smaller file' => [$headers, '1234'],
			'another type' => [['Content-Type' => 'text/html'] + $headers, '12345'],
			'no If-None-Match' => [['Content-Type' => 'application/pdf'], '12345'],
		];
		foreach ($attempts as $name => [$sendHeaders, $body]) {
			self::assertSame(403, FakeS3::request('PUT', $upload['url'], $sendHeaders, $body)['status'], $name);
		}
		self::assertSame(403, FakeS3::request('PUT', str_replace('/files/', '/files/x', $upload['url']), $headers, '12345')['status']);

		$late = self::storage([], time() - 1000)->prepareUpload('application/pdf', 5)->toArray();
		self::assertSame(403, FakeS3::request('PUT', $late['url'], $headers, '12345')['status'], 'an expired link');
	}

	public function testPrepareUploadRefusals(): void
	{
		$storage = self::storage(['max_upload_bytes' => 1048576, 'allowed_types' => ['image/*', 'application/pdf']]);
		self::assertSame('image/avif', $storage->prepareUpload('IMAGE/AVIF', 10)->type);
		$refusals = [
			['text/html', 10, 'Files of type text/html can\'t be uploaded.'],
			['', 10, 'This kind of file can\'t be uploaded.'],
			['application/pdf', 0, 'The file is empty.'],
			['application/pdf', 1048577, 'The file is too large. The limit is 1 MB.'],
		];
		foreach ($refusals as [$type, $size, $message]) {
			try {
				$storage->prepareUpload($type, $size);
				self::fail('accepted '.$type.' '.$size);
			} catch (Refused $e) {
				self::assertSame($message, $e->getMessage());
			}
		}
	}

	public function testUploadTokensCantBeForgedOrShared(): void
	{
		$storage = self::storage();
		$data = $storage->prepareUpload('image/png', 3, 'user-7')->toArray();
		self::assertSame(200, FakeS3::request('PUT', $data['url'], $data['headers'], 'abc')['status']);

		[$payload, $mac] = explode('.', $data['token']);
		$changed = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
		$changed['o'] = 'user-8';
		$forged = rtrim(strtr(base64_encode(json_encode($changed)), '+/', '-_'), '=').'.'.$mac;
		$otherSecret = new Storage(self::$s3->settings(['secret_key' => 'another secret']));

		$attempts = [
			'another user' => fn () => $storage->confirmUpload($data['token'], 'user-8'),
			'a changed token' => fn () => $storage->confirmUpload($forged, 'user-8'),
			'nonsense' => fn () => $storage->confirmUpload('abc.def', 'user-7'),
			'another secret key' => fn () => $otherSecret->confirmUpload($data['token'], 'user-7'),
			'much later' => fn () => self::storage([], time() + 900 + Storage::CONFIRM_GRACE + 60)->confirmUpload($data['token'], 'user-7'),
		];
		foreach ($attempts as $name => $attempt) {
			try {
				$attempt();
				self::fail('confirmed '.$name);
			} catch (Refused) {
				self::assertTrue(true);
			}
		}
		self::assertSame(3, $storage->confirmUpload($data['token'], 'user-7')->size);
	}

	public function testPermanentLinks(): void
	{
		$secret = str_repeat('s', 32);
		$storage = self::storage(['link_secret' => $secret]);
		$file = $storage->put('%PDF report', 'application/pdf');

		$GLOBALS['config'] = ['address' => 'https://app.example.com'];
		require_once dirname(__DIR__).'/vendor/kevinkaske/pooch/libs/view.php';
		$url = $storage->permanentLink($file->key, ['filename' => 'Report.pdf', 'type' => 'application/pdf', 'inline' => true]);
		unset($GLOBALS['config']);
		self::assertMatchesRegularExpression('#^https://app\.example\.com/files/shared/[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$#', $url);
		$token = substr($url, strrpos($url, '/') + 1);

		// Each call makes a new link; all of them keep working
		self::assertNotSame($token, $storage->permanentToken($file->key));
		self::assertSame(['key' => $file->key, 'options' => ['filename' => 'Report.pdf', 'type' => 'application/pdf', 'inline' => true]],
			$storage->readPermanentLink($token));

		// Years later, it still opens: each time with a fresh link that expires
		$later = self::storage(['link_secret' => $secret], time() + 5 * 365 * 86400);
		self::assertNotNull($later->readPermanentLink($token));
		$response = FakeS3::request('GET', $storage->openPermanentLink($token));
		self::assertSame(200, $response['status']);
		self::assertSame('%PDF report', $response['body']);
		self::assertStringStartsWith('inline; filename="Report.pdf"', $response['headers']['content-disposition']);

		// Changing the access keys doesn't break it; changing link_secret does
		self::assertNotNull(self::storage(['link_secret' => $secret, 'secret_key' => 'rotated'])->readPermanentLink($token));
		self::assertNull(self::storage(['link_secret' => str_repeat('t', 32)])->readPermanentLink($token));

		// Forged, changed and upload tokens are refused
		[$payload, $mac] = explode('.', $token);
		$data = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
		$data['k'] = 'files/someone/else';
		$changed = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=').'.'.$mac;
		$uploadToken = $storage->prepareUpload('application/pdf', 5)->token;
		foreach (['', 'abc', 'abc.def', $changed, $uploadToken, $token.'x'] as $bad) {
			self::assertNull($storage->readPermanentLink($bad), $bad);
			self::assertNull($storage->openPermanentLink($bad));
		}

		// Without link_secret there are no permanent links
		try {
			self::storage()->permanentLink($file->key);
			self::fail('made a permanent link without link_secret');
		} catch (StorageException $e) {
			self::assertStringContainsString('link_secret', $e->getMessage());
		}
	}

	public function testVirtualHostedStyleUrls(): void
	{
		$link = (new Storage([
			'endpoint' => 'https://s3.us-east-2.amazonaws.com', 'region' => 'us-east-2', 'bucket' => 'my-files',
			'access_key' => 'a', 'secret_key' => 'b', 'path_style' => false,
		]))->link('files/a.pdf');
		self::assertStringStartsWith('https://my-files.s3.us-east-2.amazonaws.com/files/a.pdf?', $link);
		self::assertStringContainsString('us-east-2%2Fs3%2Faws4_request', $link);
	}

	public function testUnreachableStorage(): void
	{
		$this->expectException(StorageException::class);
		$this->expectExceptionMessage('Could not reach the storage service');
		(new Storage(['endpoint' => 'http://127.0.0.1:1', 'timeout' => 2] + self::$s3->settings()))->info('files/a');
	}
}
