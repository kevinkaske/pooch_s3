<?php
declare(strict_types=1);

namespace PoochS3\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PoochS3\Signer;

/**
 * The examples from Amazon's S3 documentation ("Signature Calculations for the Authorization
 * Header" and "Authenticating Requests: Using Query Parameters"), with their published
 * credentials and expected signatures.
 */
final class SignerTest extends TestCase
{
	private const ACCESS_KEY = 'AKIAIOSFODNN7EXAMPLE';
	private const SECRET_KEY = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';

	private static function signer(): Signer
	{
		return new Signer(self::ACCESS_KEY, self::SECRET_KEY, 'us-east-1');
	}

	private static function may24(): int
	{
		return gmmktime(0, 0, 0, 5, 24, 2013);
	}

	public function testPresignedUrlMatchesAwsExample(): void
	{
		$url = self::signer()->presign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', [], [], 86400, self::may24());
		self::assertSame('https://examplebucket.s3.amazonaws.com/test.txt'
			.'?X-Amz-Algorithm=AWS4-HMAC-SHA256'
			.'&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request'
			.'&X-Amz-Date=20130524T000000Z&X-Amz-Expires=86400&X-Amz-SignedHeaders=host'
			.'&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404', $url);
	}

	public function testGetObjectMatchesAwsExample(): void
	{
		$headers = self::signer()->signHeaders('GET', 'https://examplebucket.s3.amazonaws.com/test.txt',
			['Range' => 'bytes=0-9'], Signer::EMPTY_PAYLOAD, self::may24());
		self::assertSame('AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,'
			.'SignedHeaders=host;range;x-amz-content-sha256;x-amz-date,'
			.'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $headers['authorization']);
		self::assertSame('20130524T000000Z', $headers['x-amz-date']);
		self::assertSame('examplebucket.s3.amazonaws.com', $headers['host']);
	}

	public function testPutObjectMatchesAwsExample(): void
	{
		// The key "test$file.text" checks that the path is encoded ($ as %24)
		$headers = self::signer()->signHeaders('PUT', 'https://examplebucket.s3.amazonaws.com/'.Signer::encodePath('test$file.text'), [
			'Date' => 'Fri, 24 May 2013 00:00:00 GMT',
			'x-amz-storage-class' => 'REDUCED_REDUNDANCY',
		], hash('sha256', 'Welcome to Amazon S3.'), self::may24());
		self::assertStringEndsWith('SignedHeaders=date;host;x-amz-content-sha256;x-amz-date;x-amz-storage-class,'
			.'Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd', $headers['authorization']);
	}

	public function testSignedHeadersAreListedInPresignedUrl(): void
	{
		$url = self::signer()->presign('PUT', 'https://r2.example.com/bucket/a.png', [],
			['Content-Type' => 'image/png', 'Content-Length' => '10', 'If-None-Match' => '*'], 60, self::may24());
		self::assertStringContainsString('X-Amz-SignedHeaders=content-length%3Bcontent-type%3Bhost%3Bif-none-match', $url);
	}

	public function testRefusesBadInput(): void
	{
		foreach ([0, Signer::MAX_EXPIRES + 1] as $expires) {
			try {
				self::signer()->presign('GET', 'https://a.example/b', [], [], $expires, self::may24());
				self::fail('expires '.$expires);
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
		$this->expectException(InvalidArgumentException::class);
		self::signer()->presign('GET', 'https://a.example/b', [], ['X-Evil' => "a\r\nb"], 60, self::may24());
	}

	public function testRefusesItsOwnQueryParameters(): void
	{
		$this->expectException(InvalidArgumentException::class);
		self::signer()->presign('GET', 'https://a.example/b', ['X-Amz-Expires' => '999999'], [], 60, self::may24());
	}
}
