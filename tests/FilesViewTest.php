<?php
declare(strict_types=1);

namespace PoochS3\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The example files page in setup/, rendered with Pooch's own view helpers. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FilesViewTest extends TestCase
{
	/** @return array<string,array{string|false,string}> */
	public static function folders(): array
	{
		return ['site root' => [false, ''], 'in a folder' => ['portal', '/portal'], 'in nested folders' => ['apps/portal', '/apps/portal']];
	}

	#[DataProvider('folders')]
	public function testEveryAddressIsInsideTheApp(string|false $indent, string $base): void
	{
		$html = self::render($indent);
		preg_match_all('/(?:href|action|src|data-upload-prepare|data-upload-confirm)="([^"]*)"/', $html, $matches);
		self::assertSame([
			$base.'/files/prepare',
			$base.'/files/confirm',
			$base.'/files/download/1?view=1',
			$base.'/files/download/1',
			$base.'/files/share/1',
			$base.'/files/delete/1',
			$base.'/files/download/2?view=1',
			$base.'/files/download/2',
			$base.'/files/unshare/2',
			$base.'/files/delete/2',
			$base.'/assets/js/pooch_s3_upload.js',
		], $matches[1]);
	}

	private static function render(string|false $indent): string
	{
		$GLOBALS['config'] = ['address' => 'https://app.example.com', 'controller_indent' => $indent];
		$file = ['filename' => 'a.png', 'size' => 2048, 'created_at' => '2027-01-01 00:00:00'];
		$view_data = ['files' => [
			['id' => 1, 'share_url' => null] + $file,
			['id' => 2, 'share_url' => 'https://app.example.com/files/shared/token'] + $file,
		]];
		ob_start();
		include dirname(__DIR__).'/setup/views/files/index.php';
		return (string) ob_get_clean();
	}
}
