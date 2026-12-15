# Changelog

What changed in each release of pooch_s3.

## [0.2.0] - 2026-12-14
### Changed
- On Packagist: install with `composer require kevinkaske/pooch_s3`, with no repository to add first.
- Needs Pooch 1.6 or later, which added `basePath()` and redirects that work for an app served from a folder.
- `prefix` can be at most 200 characters. A longer one is refused when the settings are read.

### Fixed
- The example files page works in an app served from a folder (`$config['controller_indent']`): its upload addresses,
  links, forms and script include the folder. If you copied `setup/views/files/index.php`, copy it again, or put
  `<?php echo h(basePath()); ?>` in front of each address.
- With a `prefix` longer than 91 characters, sharing a file failed because the link's token didn't fit the example
  table's `share_token` column. The column in `setup/` now holds 512 characters. If you already ran that migration and
  use a prefix that long, widen the column in a new one:
  `$this->table('files')->changeColumn('share_token', 'string', ['limit' => 512, 'null' => true])->update();`
- A very long `prefix` was accepted, then `prepareUpload()` approved uploads to keys too long for the library to use.

## [0.1.0] - 2026-12-07
The first release.

### Added
- Private file storage in Cloudflare R2 or Amazon S3, signed with AWS Signature Version 4 (no SDK).
- `link()`: download links that expire, as attachments unless the file is an image, PDF, audio or video type.
- Write-once storage: `put()` and `putFile()` send `If-None-Match: *` and throw `AlreadyExists` instead of replacing
  a file.
- Browser uploads with `prepareUpload()` and `confirmUpload()`: a link for one file, of an approved size and type, at a
  new random key, and a signed token tied to the uploading user.
- Permanent links: `permanentLink()` makes a link on your app that never expires, signed with `link_secret`.
  `openPermanentLink()` and `readPermanentLink()` check it and give a fresh expiring link, so the bucket stays
  private and the app can stop sharing a file at any time.
- `get()`, `info()`, `exists()` and `delete()`, limited to keys under the configured prefix.
- `PoochS3\HasStorage` for controllers, and an example files page in `setup/`: controller, migration, view and upload
  script, with sharing through permanent links that can be stopped.

[0.2.0]: https://github.com/kevinkaske/pooch_s3/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/kevinkaske/pooch_s3/releases/tag/v0.1.0
