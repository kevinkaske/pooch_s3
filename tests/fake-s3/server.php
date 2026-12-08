<?php
declare(strict_types=1);

// A small stand-in for S3, used by the tests through PHP's built-in server:
//   php -S 127.0.0.1:PORT tests/fake-s3/server.php
// Settings come from FAKE_S3_DIR, FAKE_S3_BUCKET, FAKE_S3_ACCESS_KEY, FAKE_S3_SECRET_KEY and
// FAKE_S3_REGION. Like S3, it refuses a request unless its SigV4 signature matches every
// signed header, a presigned URL is still valid, and a signed payload hash matches the body.
// A PUT with If-None-Match: * fails with 412 when the key already holds an object.
// It checks signatures with its own code, so the tests don't only test the library against itself.

$dir = (string) getenv('FAKE_S3_DIR');
$bucket = (string) getenv('FAKE_S3_BUCKET');
$accessKey = (string) getenv('FAKE_S3_ACCESS_KEY');
$secretKey = (string) getenv('FAKE_S3_SECRET_KEY');
$region = (string) (getenv('FAKE_S3_REGION') ?: 'auto');

function fail(int $status, string $code, string $message): never
{
	http_response_code($status);
	if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
		header('Content-Type: application/xml');
		echo '<?xml version="1.0" encoding="UTF-8"?>'."\n<Error><Code>".$code.'</Code><Message>'
			.htmlspecialchars($message, ENT_XML1).'</Message></Error>';
	}
	exit;
}

function hmac(string $key, string $data): string
{
	return hash_hmac('sha256', $data, $key, true);
}

$method = $_SERVER['REQUEST_METHOD'];

// CORS, like a bucket with a CORS rule: FAKE_S3_CORS_ORIGIN may PUT with Content-Type and If-None-Match
$corsOrigin = (string) getenv('FAKE_S3_CORS_ORIGIN');
if ($corsOrigin !== '' && ($_SERVER['HTTP_ORIGIN'] ?? '') === $corsOrigin) {
	header('Access-Control-Allow-Origin: '.$corsOrigin);
	header('Vary: Origin');
	if ($method === 'OPTIONS') {
		$asked = array_filter(array_map('trim', explode(',', strtolower((string) ($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ?? '')))));
		if (($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] ?? '') !== 'PUT' || array_diff($asked, ['content-type', 'if-none-match']) !== []) {
			fail(403, 'AccessForbidden', 'CORSResponse: This CORS request is not allowed.');
		}
		header('Access-Control-Allow-Methods: PUT');
		header('Access-Control-Allow-Headers: content-type, if-none-match');
		header('Access-Control-Max-Age: 3000');
		http_response_code(200);
		exit;
	}
}
[$path, $rawQuery] = array_pad(explode('?', $_SERVER['REQUEST_URI'], 2), 2, '');
$headers = array_change_key_case(getallheaders(), CASE_LOWER);
$body = (string) file_get_contents('php://input');

// The query, decoded once, the way S3 reads it
$query = [];
foreach ($rawQuery === '' ? [] : explode('&', $rawQuery) as $pair) {
	[$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
	$query[rawurldecode($name)] = rawurldecode($value);
}

// Find the signature, the signed headers and the time, from the query or the Authorization header
if (isset($query['X-Amz-Signature'])) {
	if (($query['X-Amz-Algorithm'] ?? '') !== 'AWS4-HMAC-SHA256') {
		fail(400, 'AuthorizationQueryParametersError', 'Unsupported algorithm');
	}
	$credential = (string) ($query['X-Amz-Credential'] ?? '');
	$amzDate = (string) ($query['X-Amz-Date'] ?? '');
	$signedHeaders = (string) ($query['X-Amz-SignedHeaders'] ?? '');
	$given = (string) $query['X-Amz-Signature'];
	$expires = (int) ($query['X-Amz-Expires'] ?? 0);
	$time = DateTimeImmutable::createFromFormat('Ymd\THis\Z', $amzDate, new DateTimeZone('UTC'));
	if ($time === false || $expires < 1 || $expires > 604800) {
		fail(400, 'AuthorizationQueryParametersError', 'Bad X-Amz-Date or X-Amz-Expires');
	}
	if (time() > $time->getTimestamp() + $expires) {
		fail(403, 'AccessDenied', 'Request has expired');
	}
	$payloadHash = 'UNSIGNED-PAYLOAD';
	$canonicalQuery = $query;
	unset($canonicalQuery['X-Amz-Signature']);
} elseif (isset($headers['authorization'])) {
	if (!preg_match('#^AWS4-HMAC-SHA256 Credential=([^,]+),\s*SignedHeaders=([^,]+),\s*Signature=([0-9a-f]{64})$#', $headers['authorization'], $match)) {
		fail(400, 'InvalidArgument', 'Unreadable Authorization header');
	}
	[, $credential, $signedHeaders, $given] = $match;
	$amzDate = (string) ($headers['x-amz-date'] ?? '');
	$time = DateTimeImmutable::createFromFormat('Ymd\THis\Z', $amzDate, new DateTimeZone('UTC'));
	if ($time === false || abs(time() - $time->getTimestamp()) > 900) {
		fail(403, 'RequestTimeTooSkewed', 'The request time is too far from the server time');
	}
	$payloadHash = (string) ($headers['x-amz-content-sha256'] ?? '');
	if ($payloadHash !== 'UNSIGNED-PAYLOAD' && !hash_equals(hash('sha256', $body), $payloadHash)) {
		fail(400, 'XAmzContentSHA256Mismatch', 'The body does not match x-amz-content-sha256');
	}
	$canonicalQuery = $query;
} else {
	fail(403, 'AccessDenied', 'Anonymous access is not allowed: the bucket is private');
}

$scope = substr($amzDate, 0, 8).'/'.$region.'/s3/aws4_request';
if ($credential !== $accessKey.'/'.$scope) {
	fail(403, 'InvalidAccessKeyId', 'Unknown access key or wrong scope');
}
$names = explode(';', $signedHeaders);
if (!in_array('host', $names, true)) {
	fail(403, 'AccessDenied', 'host must be signed');
}

// The canonical request, built from what this request actually sent
$canonicalHeaders = '';
foreach ($names as $name) {
	$value = $name === 'host' ? (string) $_SERVER['HTTP_HOST'] : ($headers[$name] ?? null);
	if ($value === null) {
		fail(403, 'SignatureDoesNotMatch', 'Signed header '.$name.' was not sent');
	}
	$canonicalHeaders .= $name.':'.preg_replace('/ +/', ' ', trim((string) $value))."\n";
}
$pairs = [];
foreach ($canonicalQuery as $name => $value) {
	$pairs[] = rawurlencode((string) $name).'='.rawurlencode((string) $value);
}
sort($pairs, SORT_STRING);
$canonical = implode("\n", [$method, $path, implode('&', $pairs), $canonicalHeaders, $signedHeaders, $payloadHash]);
$key = hmac(hmac(hmac(hmac('AWS4'.$secretKey, substr($amzDate, 0, 8)), $region), 's3'), 'aws4_request');
$expected = bin2hex(hmac($key, "AWS4-HMAC-SHA256\n".$amzDate."\n".$scope."\n".hash('sha256', $canonical)));
if (!hash_equals($expected, $given)) {
	fail(403, 'SignatureDoesNotMatch', 'The request signature does not match');
}

// The object: path-style, /bucket/key
$parts = explode('/', ltrim($path, '/'), 2);
if ($parts[0] !== $bucket) {
	fail(404, 'NoSuchBucket', 'No such bucket');
}
$objectKey = rawurldecode($parts[1] ?? '');
if ($objectKey === '') {
	fail(400, 'InvalidRequest', 'No key');
}
$file = $dir.'/'.hash('sha256', $objectKey);
$meta = is_file($file.'.json') ? json_decode((string) file_get_contents($file.'.json'), true) : null;

switch ($method) {
	case 'PUT':
		if (($headers['if-none-match'] ?? '') === '*' && $meta !== null) {
			fail(412, 'PreconditionFailed', 'At least one of the pre-conditions you specified did not hold');
		}
		if (isset($headers['content-length']) && (int) $headers['content-length'] !== strlen($body)) {
			fail(400, 'IncompleteBody', 'The body is not the length given in Content-Length');
		}
		file_put_contents($file, $body);
		$etag = '"'.md5($body).'"';
		file_put_contents($file.'.json', json_encode(['key' => $objectKey, 'type' => $headers['content-type'] ?? 'binary/octet-stream',
			'etag' => $etag, 'modified' => time()]));
		header('ETag: '.$etag);
		http_response_code(200);
		exit;

	case 'GET':
	case 'HEAD':
		if ($meta === null) {
			fail(404, 'NoSuchKey', 'The specified key does not exist.');
		}
		header('Content-Type: '.($query['response-content-type'] ?? $meta['type']));
		if (isset($query['response-content-disposition'])) {
			header('Content-Disposition: '.$query['response-content-disposition']);
		}
		header('ETag: '.$meta['etag']);
		header('Last-Modified: '.gmdate('D, d M Y H:i:s', $meta['modified']).' GMT');
		header('Content-Length: '.filesize($file));
		if ($method === 'GET') {
			readfile($file);
		}
		exit;

	case 'DELETE':
		@unlink($file);
		@unlink($file.'.json');
		http_response_code(204);
		exit;
}
fail(405, 'MethodNotAllowed', 'Method not allowed');
