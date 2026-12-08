# pooch_s3

Private file storage for [Pooch](https://github.com/kevinkaske/pooch) apps, in a Cloudflare R2 or Amazon S3 bucket.

- **Private:** files can only be reached through links that expire, made by your app for someone it has checked.
  Nothing in the bucket is public.
- **Write-once:** every write asks the storage service to refuse it if a file is already stored under the key, so a
  stored file can never be replaced: not by your code, and not by a reused upload link.
- **Direct browser uploads:** the browser sends the file straight to the bucket, through a link that accepts one file,
  of the size and type your app approved, at a new random key. Large files never pass through PHP.
- Safe downloads: files download as attachments unless they're a type that can't run scripts (images, PDF, audio,
  video), so an uploaded HTML or SVG file can't attack your users.
- No SDK: requests are signed with AWS Signature Version 4 in a few hundred lines, checked against Amazon's published
  examples.

Requires PHP 8.3+ with the curl extension, and Pooch 1.5+.

## Contents
- [Install](#install)
- [Set up](#set-up)
- [Use it](#use-it)
- [How it keeps files private](#how-it-keeps-files-private)
- [Development](#development)

## Install

Until the package is on Packagist, add the repository to your app's `composer.json`, then require it:

```json
"repositories": [
	{ "type": "vcs", "url": "https://github.com/kevinkaske/pooch_s3" }
]
```

```shell
composer require kevinkaske/pooch_s3
```

## Set up

### 1. The bucket

**Cloudflare R2**
1. Create a bucket. Leave **Public access** off: no r2.dev URL and no custom domain.
2. Under **Manage API tokens**, create a token with **Object Read & Write** permission, for this bucket only. Note the
   Access Key ID, the Secret Access Key, and the S3 endpoint, `https://<account id>.r2.cloudflarestorage.com`.
3. Under the bucket's **Settings**, add a CORS policy so browsers can upload from your site (skip this if only your
   server writes files):
   ```json
   [
   	{
   		"AllowedOrigins": ["https://app.example.com"],
   		"AllowedMethods": ["PUT"],
   		"AllowedHeaders": ["content-type", "if-none-match"],
   		"MaxAgeSeconds": 3600
   	}
   ]
   ```

**Amazon S3**
1. Create a bucket with **Block all public access** on (the default).
2. Create an IAM user (or role) for the app with only this policy. `s3:ListBucket` lets the app tell a missing file from
   a forbidden one: without it, S3 answers 403 for files that don't exist.
   ```json
   {
   	"Version": "2012-10-17",
   	"Statement": [
   		{
   			"Effect": "Allow",
   			"Action": ["s3:GetObject", "s3:PutObject", "s3:DeleteObject"],
   			"Resource": "arn:aws:s3:::my-app-files/files/*"
   		},
   		{
   			"Effect": "Allow",
   			"Action": "s3:ListBucket",
   			"Resource": "arn:aws:s3:::my-app-files",
   			"Condition": { "StringLike": { "s3:prefix": "files/*" } }
   		}
   	]
   }
   ```
3. Add the same CORS rule as for R2 under the bucket's **Permissions**.

Other S3-compatible services work too, as long as they support SigV4 presigned URLs and `If-None-Match: *` on PUT.
Without that header, writes aren't write-once.

### 2. Config

Keep the keys out of your code. In `config/config.php`:

```php
$config['s3'] = array(
	'endpoint' => env('S3_ENDPOINT'),     // R2: https://<account id>.r2.cloudflarestorage.com
	'region' => env('S3_REGION', 'auto'), // R2: auto. S3: the bucket's region, such as us-east-1
	'bucket' => env('S3_BUCKET'),
	'access_key' => env('S3_ACCESS_KEY'),
	'secret_key' => env('S3_SECRET_KEY'),
);
```

and in `.env` on the server (see [Keeping secrets out of your code](https://github.com/kevinkaske/pooch/blob/master/DEPLOYMENT.md#keeping-secrets-out-of-your-code)):

```shell
S3_ENDPOINT=https://0123456789abcdef.r2.cloudflarestorage.com
S3_BUCKET=my-app-files
S3_ACCESS_KEY=...
S3_SECRET_KEY="..."
```

For Amazon S3, the endpoint is `https://s3.<region>.amazonaws.com`.

All settings, with their defaults:

| Key | Default | |
| --- | --- | --- |
| `endpoint`, `bucket`, `access_key`, `secret_key` | `''` | Required. The endpoint must use `https://`. |
| `region` | `auto` | `auto` for R2; the bucket's region for S3. |
| `path_style` | `true` | Address files as `endpoint/bucket/key`. `false` uses `bucket.endpoint/key`. |
| `prefix` | `files/` | Folder every key starts with. The library refuses keys outside it. |
| `link_ttl` | `300` | Seconds a download link lasts. At most 604800 (7 days). |
| `upload_ttl` | `900` | Seconds an upload link lasts. |
| `max_upload_bytes` | `10485760` (10 MB) | Largest browser upload. At most 5 GiB. |
| `allowed_types` | PNG, JPEG, GIF, WebP and PDF | Content types browsers may upload. `'image/*'` allows every image type. |
| `timeout` | `120` | Seconds to wait for the storage service on server-side requests. |

### 3. A files page (optional)

`setup/` has a complete example: signed-in users upload files from the browser, see their own files, open or download
them through expiring links, and delete them.

1. Copy `setup/20260101000000_create_files.php` into your `migrations/` folder, give it a current timestamp, and run
   `vendor/bin/phinx migrate`.
2. Copy `setup/files_controller.php` to `controllers/`, `setup/views/files/index.php` to `views/files/`, and
   `setup/public/assets/js/pooch_s3_upload.js` to `public/assets/js/`.
3. In the controller, change `fileOwner()` to return your signed-in user's id (it reads `$_SESSION['user_id']`).
4. Your layout needs `<?php echo csrfMetaTag(); ?>` in its `<head>`. New Pooch apps have it.

| Route | |
| --- | --- |
| `GET /files` | The signed-in user's files, with an upload button. |
| `POST /files/prepare` (`type`, `size`) | Approves one upload and returns its link, as JSON. |
| `POST /files/confirm` (`token`, `filename`) | Checks that the upload arrived and records it. |
| `GET /files/download/ID` | Redirects to a 5-minute link. Add `?view=1` to open images and PDFs in the browser. |
| `POST /files/delete/ID` | Deletes the file from the bucket and the table. |

## Use it

Add `PoochS3\HasStorage` to a controller to get `$this->storage()`, or create one anywhere with
`PoochS3\Storage::fromConfig()`.

### Download links

```php
$url = $this->storage()->link($file['storage_key'], array('filename' => $file['filename']));
$this->redirect($url, true);
```

Check that the visitor may see the file *before* making the link: anyone who has the link can use it until it expires.

| Option | |
| --- | --- |
| `ttl` | Seconds the link lasts. Default `link_ttl`. |
| `filename` | The name the browser saves the file as. |
| `inline` | `true` to show the file in the browser instead of downloading it. Only works when `type` is an image, PDF, audio or video type; anything else still downloads. |
| `type` | The file's content type, for `inline`. |

### Browser uploads

Three steps; the example controller and `pooch_s3_upload.js` do all of them.

1. **Your app approves the upload.** The browser posts the file's type and size, and your action returns the link:
   ```php
   $upload = $this->storage()->prepareUpload($_POST['type'], (int)$_POST['size'], $userId);
   $this->json($upload->toArray()); // url, method, headers, token, expires_at
   ```
   `prepareUpload()` throws `PoochS3\Refused`, with a message you can show, for a type that isn't in `allowed_types`,
   an empty file, or one over `max_upload_bytes`.
2. **The browser uploads the file** with a PUT to `url`, sending `headers`. The storage service refuses any other
   size, type or key, an expired link, and a second use of the link.
3. **Your app confirms it.** The browser posts `token` back:
   ```php
   $file = $this->storage()->confirmUpload($_POST['token'], $userId); // a PoochS3\StoredFile
   // save $file->key, $file->size and $file->type with your record
   ```
   `confirmUpload()` throws `PoochS3\Refused` if the token isn't valid, belongs to another user, is more than an hour
   past the link's expiry, or the file never arrived.

### From the server

```php
$storage = PoochS3\Storage::fromConfig();

$file = $storage->put($pdfBytes, 'application/pdf');                 // a new random key
$file = $storage->putFile('/tmp/export.csv', 'text/csv');            // streamed from disk, up to 5 GiB
$file = $storage->put($bytes, 'application/pdf', 'files/invoices/2027-0042.pdf'); // your own key, under the prefix

$bytes = $storage->get($file->key);
$info = $storage->info($file->key);  // a StoredFile, or null if nothing is stored there
$storage->delete($file->key);
```

| Method | |
| --- | --- |
| `link($key, $options)` | A download link that expires. |
| `prepareUpload($type, $size, $owner)` | An `Upload`: a one-time upload link and its token. |
| `confirmUpload($token, $owner)` | The uploaded `StoredFile`, once it has arrived. |
| `put($bytes, $type, $key = null)` | Stores bytes. Throws `AlreadyExists` if `$key` is taken. |
| `putFile($path, $type, $key = null)` | Stores a file from disk. Throws `AlreadyExists` if `$key` is taken. |
| `get($key)` | The file's contents. Throws `NotFound`. |
| `info($key)` / `exists($key)` | Size, type, ETag and last-modified time, or `null` / `false`. |
| `delete($key)` | Deletes the file. Deleting a missing file isn't an error. |
| `newKey()` | A new random key under the prefix. |

`StoredFile` has `key`, `size`, `type`, `etag` and `lastModified`. Errors from the storage service throw
`PoochS3\StorageException` (with `status` and `errorCode`), or its subclasses `AlreadyExists` and `NotFound`. Log those
rather than showing them to visitors.

## How it keeps files private

- **The bucket is private.** Every request is signed with your keys. A download link is signed for one file, one method
  (GET) and one way of downloading it, and stops working after `ttl` seconds. Changing anything in it breaks the
  signature.
- **Links are like passwords until they expire.** Anyone who has one can use it. Keep `link_ttl` short, make links only
  after checking who's asking, and don't log them or put them in pages that are cached or shared.
- **Writes never replace a file.** Every PUT sends `If-None-Match: *`, so the storage service refuses it (HTTP 412) when
  the key holds a file. `put()` and `putFile()` throw `AlreadyExists`; a reused upload link fails.
- **Upload links accept only what was approved.** The file's size, content type and `If-None-Match` are signed into the
  link, at a key with 128 random bits that nobody can guess or choose. A bigger file, another type, or another key is
  refused by the storage service.
- **Upload tokens can't be forged or shared.** A token is signed with a key derived from your secret key, and names the
  owner you passed in, so one user can't confirm another's upload.
- **Downloads can't run scripts on your site.** Files are attachments unless you ask for `inline` and the type is an
  image, PDF, audio or video type. They're also served from the storage service's domain, not yours.
- **Keys stay inside the prefix.** Every method refuses a key outside `prefix`, or one with `..`, empty or unusual parts,
  so a key from a form or a database row can't reach other files.

Write-once means files can't be *changed*; `delete()` still removes them. If files must be kept for a set time, turn on
[S3 Object Lock](https://docs.aws.amazon.com/AmazonS3/latest/userguide/object-lock.html) or
[R2 bucket locks](https://developers.cloudflare.com/r2/buckets/bucket-locks/), and give the app's key no delete
permission.

A browser can upload a file and never confirm it (closing the tab, for example). That file stays in the bucket with no
record in your app. It's at most `max_upload_bytes`, under a key nobody knows.

## Development

```shell
composer install
composer test
```

The signing tests use Amazon's published SigV4 examples. The storage tests run against `tests/fake-s3/server.php`, a
small S3 stand-in started with PHP's built-in server. It checks every signature with its own code, enforces expiry,
signed headers and `If-None-Match: *`, and answers CORS preflights.
