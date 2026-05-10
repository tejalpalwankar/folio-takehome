ALTER TABLE documents ADD COLUMN slug TEXT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS documents_slug_idx ON documents (slug);
