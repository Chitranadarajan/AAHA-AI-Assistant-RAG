# AAHA Solutions AI Assistant

Production-hardened PHP and JavaScript chatbot powered by local Ollama models.
Version **1.1.0**.

This is a genuine retrieval-augmented generation (RAG) application. It indexes
AAHA's verified company profile, retrieves relevant sections for each question,
and sends only that evidence to the chat model. It does not fine-tune or change
the model's weights.

## Architecture

1. A CLI-only indexer extracts and section-chunks the company profile.
2. Ollama `embeddinggemma` creates embeddings stored in MySQL.
3. Each user question is ranked with hybrid semantic and lexical retrieval.
4. Relevant evidence and limited conversation context are sent once to
   Ollama `qwen3:4b`.
5. The prompt requires grounded answers and a fixed fallback when evidence is
   insufficient.
6. The browser renders all answer and source text with safe DOM text nodes.

## Requirements

- PHP 8.1+ with `curl`, `json`, `openssl`, `pdo_mysql`, and `PDO`
- `mbstring` recommended; the included Composer polyfill provides a fallback
- `zip` and `dom` for DOCX indexing
- MySQL 8+ or MariaDB 10.5+
- Ollama with `qwen3:4b` and `embeddinggemma`
- Apache 2.4 or Nginx with PHP-FPM for production

The included `vendor` directory supports a simple XAMPP handoff. For a clean
deployment, install dependencies from the lock file:

```bash
composer install --no-dev --classmap-authoritative
```

## Local XAMPP setup

1. Put the folder at:

   ```text
   C:\xampp\htdocs\AAHA-AI-Assistant-RAG
   ```

2. Start Apache and MySQL.

3. Install and start the models:

   ```powershell
   ollama pull qwen3:4b
   ollama pull embeddinggemma
   ollama serve
   ```

4. Create the local environment:

   ```powershell
   Copy-Item .env.example .env
   ```

5. Build the database and knowledge index:

   ```powershell
   C:\xampp\php\php.exe scripts\index_aaha_kb.php
   ```

6. Verify the complete stack:

   ```powershell
   C:\xampp\php\php.exe scripts\self_check.php
   ```

7. Open `http://localhost/AAHA-AI-Assistant-RAG/`.

The development example enables `DB_AUTO_SETUP=true` for convenience. Never use
that setting in production.

## Production deployment

### 1. Install application files

Deploy the project to a non-writable release directory such as
`/var/www/aaha-assistant`. Only the PHP service account needs read access to the
code and `.env`. Do not expose Ollama's port to the public internet.

```bash
composer install --no-dev --classmap-authoritative
cp .env.production.example .env
```

Generate independent application and health secrets:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Replace every `REPLACE_*` value, set the real HTTPS `APP_URL`, and restrict the
environment file:

```bash
chmod 640 .env
```

`APP_URL` must include a subdirectory when the assistant is hosted under one,
for example `https://example.com/assistant`.

### 2. Provision MySQL with separate privileges

Import `setup.sql` as a database administrator. It creates the default
`aaha_rag_chatbot` schema; edit the SQL first if using a different `DB_NAME`.

```bash
mysql -u root -p < setup.sql
```

Create a restricted runtime account:

```sql
CREATE USER 'aaha_app'@'127.0.0.1'
IDENTIFIED BY 'use-a-long-unique-password';

GRANT SELECT, INSERT, UPDATE, DELETE
ON aaha_rag_chatbot.*
TO 'aaha_app'@'127.0.0.1';
```

Set those credentials in `.env` and keep `DB_AUTO_SETUP=false`. The web APIs
then perform no database DDL.

For local bootstrap only, `php scripts/setup_database.php` can create the
schema when the configured account has `CREATE` privileges.

### 3. Start private Ollama

```bash
ollama pull qwen3:4b
ollama pull embeddinggemma
ollama serve
```

Bind Ollama to localhost or a private network and run it under a dedicated
service account. Re-index after changing `EMBED_MODEL`.

### 4. Index, verify, and serve

```bash
php scripts/index_aaha_kb.php
php scripts/self_check.php
```

The self-check must end with `READY`. Customize one template in `deploy/` for
Apache or Nginx/PHP-FPM, validate the server configuration, and enable HTTPS.
The templates deny all web access to internal, knowledge, vendor, migration,
deployment, and CLI files.

### 5. Schedule retention

Run this daily as the application user:

```bash
php scripts/cleanup.php
```

`deploy/cron.example` provides a starting schedule. It deletes chats older than
`CHAT_RETENTION_DAYS` and old rate-limit counters. Configure log rotation for
the web server, PHP, and cleanup logs.

## Updating company knowledge

The supplied factual source is:

```text
knowledge/AAHA_Solutions_Knowledge_Base.txt
```

After editing it, rebuild the index:

```bash
php scripts/index_aaha_kb.php
```

The indexer also accepts TXT, Markdown, CSV, DOCX, or PDF:

```bash
php scripts/index_aaha_kb.php "/secure/path/company-profile.pdf" "AAHA Solutions Profile"
```

Indexing is CLI-only and transactional: a failed embedding run leaves the
previous working document index intact.

## Environment reference

| Variable | Development default | Production guidance |
|---|---:|---|
| `APP_ENV` | `development` | `production` |
| `APP_URL` | localhost URL | Exact public HTTPS URL |
| `APP_KEY` | Development-only value | Unique random secret, 32+ characters |
| `ALLOW_INSECURE_HTTP` | `true` | `false` |
| `LOG_LEVEL` | `debug` | `warning` or `error` |
| `DB_HOST` / `DB_PORT` | `127.0.0.1:3306` | Private database endpoint |
| `DB_NAME` | `aaha_rag_chatbot` | Match the provisioned schema |
| `DB_USER` | `root` | Restricted application account |
| `DB_AUTO_SETUP` | `true` | Must be `false` |
| `DB_SSL_CA` | empty | CA path for remote MySQL TLS |
| `OLLAMA_URL` | `http://127.0.0.1:11434` | Private endpoint only |
| `OLLAMA_NUM_CTX` | `8192` | Chat context window; higher values use more memory |
| `CHAT_MODEL` | `qwen3:4b` | Installed Ollama chat model |
| `EMBED_MODEL` | `embeddinggemma` | Installed embedding model |
| `TOP_K` | `5` | Maximum retrieved evidence chunks |
| `MIN_RELEVANCE_SCORE` | `0.22` | Grounding cutoff |
| `VECTOR_WEIGHT` | `0.72` | Semantic share of hybrid ranking |
| `MAX_MESSAGE_CHARS` | `2000` | API input limit |
| `RATE_LIMIT_PER_MINUTE` | `20` | Application limit per client IP |
| `CHAT_RETENTION_DAYS` | `30` | Stored chat retention |
| `TRUSTED_PROXY_IPS` | empty | Exact trusted proxy IPs, comma-separated |
| `HEALTH_TOKEN` | empty | 32+ character production diagnostics token |

Only configure `TRUSTED_PROXY_IPS` when a known proxy supplies
`X-Forwarded-For` and `X-Forwarded-Proto`. The included direct Nginx FastCGI
example does not require it. Add infrastructure rate limiting as well as the
application limit for a public deployment.

## API

| Endpoint | Method | Purpose |
|---|---|---|
| `api/chat.php` | `POST` | Retrieve evidence and produce one grounded answer |
| `api/history.php` | `GET` | Restore a server-signed browser session |
| `api/history.php` | `DELETE` | Delete the current session |
| `api/health.php` | `GET` | Readiness check |

First chat request:

```json
{
  "session_id": "",
  "message": "Where are AAHA Solutions offices located?"
}
```

The server returns a signed session ID. The browser stores and reuses it; a
client cannot mint a valid session ID without `APP_KEY`.

In production, the health endpoint returns only status, version, and a request
ID. Operators can request safe diagnostics:

```bash
curl -H "X-Health-Token: YOUR_HEALTH_TOKEN" \
  https://assistant.example.com/api/health.php
```

## Security and privacy behavior

- Production configuration is validated before chat and history requests.
- Production requires HTTPS unless explicitly overridden.
- Session IDs are random and HMAC-signed by the server.
- API requests enforce same-origin browser signals and JSON content types.
- Knowledge uploads are not available over HTTP.
- Prompts treat retrieved content as untrusted evidence, not instructions.
- SQL queries use prepared statements; production web traffic does not run DDL.
- Chat output and source labels are rendered with `textContent`, not HTML.
- Error responses hide database, path, Ollama, and configuration details.
- Structured logs exclude questions, model answers, document content, secrets,
  and session/client keys.
- Detailed readiness information requires `HEALTH_TOKEN` in production.
- Stored chats are anonymous but may contain personal data entered by users;
  choose an appropriate retention period and publish a privacy notice.

This chatbot intentionally has no end-user login. Put authentication in front
of it if the indexed knowledge or chat service should not be public.

## Upgrade from 1.0.0

Back up MySQL, deploy the new code, run
`migrations/001_v1_to_v2.sql` as a database administrator, replace the
production `.env` from the new template, re-index, then run the self-check.
Previously browser-generated session IDs are intentionally invalidated.

## Backup and rollback

- Back up the database before schema changes and on a regular schedule.
- Keep `.env` in a secrets manager or encrypted backup, separate from releases.
- Keep the previous application release available for rollback.
- Re-indexing can recreate embeddings from the source profile, but database
  backups are required to preserve chat history.
- Do not roll application version 1.0 back after applying schema version 2
  without testing against a restored database snapshot.

## Troubleshooting

### Self-check reports invalid configuration

Confirm `APP_URL`, `APP_KEY`, `DB_*`, model names, and `HEALTH_TOKEN`. Production
rejects placeholder secrets, insecure URLs, and `DB_AUTO_SETUP=true`.

### Database is unavailable

Import `setup.sql` for a fresh deployment or the versioned migration for an
upgrade. Confirm the restricted account and, for a remote database, its TLS CA.

### Ollama or a model is unavailable

Run `ollama list`, verify both configured model names, and confirm that
`OLLAMA_URL` is reachable from PHP. The first answer may be slower while the
chat model loads.

### Knowledge index is unavailable

Run `php scripts/index_aaha_kb.php`, then rerun `php scripts/self_check.php`.
Re-index whenever the embedding model or factual source changes.

### Browser reports backend offline

Serve the folder through PHP; do not open `index.html` directly. Check the PHP
error log using the response's request ID. PHP's built-in server is for local
development only because it does not enforce `.htaccess`.
