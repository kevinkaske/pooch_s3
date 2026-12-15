<?php
declare(strict_types=1);

namespace PoochS3\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PoochS3\ContentType;
use PoochS3\Disposition;
use PoochS3\Keys;
use PoochS3\Settings;
use PoochS3\Storage;

final class HelpersTest extends TestCase
{
	private const VALID = [
		'endpoint' => 'https://abc123.r2.cloudflarestorage.com/',
		'bucket' => 'my-files',
		'access_key' => 'a',
		'secret_key' => 'b',
	];

	public function testSettingsDefaults(): void
	{
		$settings = Settings::fromConfig(['s3' => self::VALID]);
		self::assertTrue($settings['configured']);
		self::assertSame('https://abc123.r2.cloudflarestorage.com', $settings['endpoint']);
		self::assertSame('auto', $settings['region']);
		self::assertSame('files/', $settings['prefix']);
		self::assertSame(300, $settings['link_ttl']);
		self::assertFalse(Settings::fromConfig([])['configured']);
	}

	public function testSettingsRefuseUnsafeValues(): void
	{
		$bad = [
			['endpoint' => 'http://abc123.r2.cloudflarestorage.com'],      // plain http to another computer
			['endpoint' => 'https://example.com/some/path'],
			['endpoint' => 'https://user:pass@example.com'],
			['bucket' => 'Bad_Bucket'],
			['bucket' => 'a'],
			['region' => 'us east'],
			['prefix' => '/files/'],
			['prefix' => 'files'],
			['prefix' => '../files/'],
			['prefix' => 'a/./b/'],
			['prefix' => str_repeat('x', 200).'/'],                        // 201 characters
			['link_ttl' => 0],
			['link_ttl' => 604801],
			['link_ttl' => '5 minutes'],
			['max_upload_bytes' => 6 * 1024 * 1024 * 1024],
			['allowed_types' => ['text/html; charset=utf-8']],
			['allowed_types' => ['*']],
			['link_secret' => 'too short'],
			['permanent_path' => 'files/shared'],
			['permanent_path' => '/files/shared/'],
			['permanent_path' => '/files/../x'],
		];
		foreach ($bad as $change) {
			try {
				Settings::normalize($change + self::VALID);
				self::fail('accepted '.json_encode($change));
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
		self::assertSame('http://127.0.0.1:9000', Settings::normalize(['endpoint' => 'http://127.0.0.1:9000'] + self::VALID)['endpoint']);
		self::assertSame('', Settings::normalize(['prefix' => ''] + self::VALID)['prefix']);
	}

	public function testTheLongestPrefixFitsTheSetupTable(): void
	{
		$prefix = str_repeat('x', 199).'/';
		$storage = new Storage(['prefix' => $prefix, 'link_secret' => str_repeat('s', 32)] + self::VALID);
		$key = $storage->prepareUpload('image/png', 123)->key;
		$token = $storage->permanentToken($key);
		self::assertSame($key, $storage->readPermanentLink($token)['key']);

		$migration = file_get_contents(dirname(__DIR__).'/setup/20260101000000_create_files.php');
		foreach (['storage_key' => $key, 'share_token' => $token] as $column => $value) {
			self::assertSame(1, preg_match("/addColumn\\('{$column}', 'string', \\['limit' => (\\d+)/", $migration, $match));
			self::assertLessThanOrEqual((int) $match[1], strlen($value), $column);
		}
	}

	public function testKeys(): void
	{
		$key = Keys::generate('files/', gmmktime(0, 0, 0, 3, 9, 2027));
		self::assertMatchesRegularExpression('#^files/2027/03/[0-9a-f]{32}$#', $key);
		self::assertNotSame($key, Keys::generate('files/', gmmktime(0, 0, 0, 3, 9, 2027)));
		self::assertSame('files/a/b.pdf', Keys::check('files/a/b.pdf', 'files/'));

		$bad = ['files/', 'other/a.pdf', 'files/../secrets', 'files/./a', 'files//a', 'files/a/', '/files/a',
			'files/a b', "files/a\nb", 'files/%2e%2e/x', 'files/ä', 'filesx/a', str_repeat('a', 1025)];
		foreach ($bad as $key) {
			try {
				Keys::check($key, 'files/');
				self::fail('accepted '.json_encode($key));
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	public function testDisposition(): void
	{
		self::assertSame('attachment', Disposition::header(null, false));
		self::assertSame('inline', Disposition::header('', true));
		self::assertSame('attachment; filename="report.pdf"; filename*=UTF-8\'\'report.pdf', Disposition::header('report.pdf', false));
		self::assertSame('attachment; filename="r_sum_.pdf"; filename*=UTF-8\'\'r%C3%A9sum%C3%A9.pdf', Disposition::header('résumé.pdf', false));
		// Quotes, folders, line breaks and other header tricks never reach the header as typed
		$header = Disposition::header("../a\"b\r\nX-Evil: 1\\c.pdf", false);
		self::assertStringNotContainsString("\n", $header);
		self::assertStringNotContainsString("\r", $header);
		self::assertSame('attachment; filename="_a_bX-Evil: 1_c.pdf"; filename*=UTF-8\'\'_a%22bX-Evil%3A%201_c.pdf', $header);
		self::assertStringStartsWith('attachment; filename="_', Disposition::header("\xff\xfe.pdf", false));
		self::assertSame(200, strlen(explode('"', Disposition::header(str_repeat('a', 300), false))[1]));
	}

	public function testContentTypes(): void
	{
		self::assertTrue(ContentType::allowed('image/png', ['image/*']));
		self::assertTrue(ContentType::allowed('application/pdf', ['image/png', 'application/pdf']));
		self::assertFalse(ContentType::allowed('image/svg+xml', ['image/png']));
		self::assertFalse(ContentType::allowed('imagex/png', ['image/*']));
		self::assertFalse(ContentType::allowed("image/png\r\nx: y", ['image/*']));
		self::assertFalse(ContentType::allowed('', ['image/*']));
		self::assertTrue(ContentType::inlineSafe('image/png'));
		self::assertFalse(ContentType::inlineSafe('image/svg+xml'));
		self::assertFalse(ContentType::inlineSafe('text/html'));
	}
}
