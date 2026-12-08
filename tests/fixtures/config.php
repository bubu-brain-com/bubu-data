<?php
const SESSION_NAME = 'BUBU_QA_SESSION';
const FORCE_SSL = false;
const DEBUG = true;
const APP_SECRET = 'isolated-generated-test-fixture-only';
const MAX_FILE_SIZE = 5242880;
const MAX_AGENTS = 5;
const DEFAULT_STORAGE_LIMIT = 5368709120;
const DB_PATH = '/app/private/data/vault.db';
const ADMIN_PASSWORD_HASH = '';
function enforce_ssl(): void {}
function base_url(): string { return 'https://example.test'; }
