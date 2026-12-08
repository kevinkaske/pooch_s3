# Changelog

What changed in each release of pooch_s3.

## Unreleased
### Added
- Private file storage in Cloudflare R2 or Amazon S3, signed with AWS Signature Version 4 (no SDK).
- `link()`: download links that expire, as attachments unless the file is an image, PDF, audio or video type.
- Write-once storage: `put()` and `putFile()` send `If-None-Match: *` and throw `AlreadyExists` instead of replacing
  a file.
- Browser uploads with `prepareUpload()` and `confirmUpload()`: a link for one file, of an approved size and type, at a
  new random key, and a signed token tied to the uploading user.
- `get()`, `info()`, `exists()` and `delete()`, limited to keys under the configured prefix.
- `PoochS3\HasStorage` for controllers, and an example files page in `setup/`: controller, migration, view and upload
  script.
