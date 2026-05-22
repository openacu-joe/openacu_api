# OpenACU API

## Description
The API for Open ACU's mobile apps

## Requirements
- **Raw PHP** — no Composer, no frameworks, no PSR autoloaders
- **MySQLi** (not PDO) — mirrors the existing app's DB pattern
- **Two MySQL databases per tenant:** `oasand` (master) + `sa_[account]` (per-clinic)
- **Auth:** opaque 64-char hex bearer tokens (no JWT)
- **Push notifications:** APNs via raw cURL HTTP/2 (no Firebase, no library)
