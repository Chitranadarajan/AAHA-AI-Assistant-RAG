# Changelog

## 1.1.0 — Production hardening

- Added fail-closed production configuration and HTTPS validation.
- Replaced browser-generated session IDs with server-signed session tokens.
- Removed schema DDL from normal production web requests.
- Added same-origin enforcement, restrictive headers, structured safe logging, and proxy-aware client handling.
- Added private detailed health checks, deployment examples, data retention cleanup, and a production self-check.
- Added schema versioning and indexes for embeddings, chat retention, and rate-limit maintenance.
- Preserved hybrid RAG retrieval, grounded fallback behavior, and safe text-only browser rendering.

## 1.0.0 — RAG rebuild

- Rebuilt the intern prototype as a PHP, JavaScript, MySQL, and Ollama RAG assistant.
- Added section-aware knowledge chunking, semantic embeddings, lexical fallback, source disclosure, and prompt-injection defenses.
