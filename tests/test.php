<?php

require __DIR__ . '/../lib/bootstrap.php';

system('php ' . escapeshellarg(__DIR__ . '/../seed.php') . ' > /dev/null', $rc);
if ($rc !== 0) {
    fwrite(STDERR, "seed failed\n");
    exit(1);
}

$pass = 0;
$fail = 0;

/**
 * Each test runs inside a transaction that is always rolled back,
 * so tests are fully isolated: inserts in one test never bleed into the next.
 */
function test(string $name, callable $fn): void {
    global $pass, $fail;
    db()->beginTransaction();
    try {
        $fn();
        db()->rollBack();
        echo "  [ok] {$name}\n";
        $pass++;
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        echo "  [FAIL] {$name}: " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assert_true($cond, string $msg = ''): void {
    if (!$cond) {
        throw new RuntimeException($msg !== '' ? $msg : 'expected true');
    }
}

function assert_equals($expected, $actual, string $msg = ''): void {
    if ($expected !== $actual) {
        $detail = var_export($actual, true) . ' (expected ' . var_export($expected, true) . ')';
        throw new RuntimeException($msg !== '' ? "{$msg}: {$detail}" : $detail);
    }
}

echo "\nRunning tests:\n\n";

// ----------------------------------------------------------------
// Original baseline
// ----------------------------------------------------------------

echo "-- Baseline\n";

test('seeded share link resolves to the seeded document', function () {
    $stmt = db()->prepare('
        SELECT d.title
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        LIMIT 1
    ');
    $stmt->execute();
    $row = $stmt->fetch();
    assert_true($row !== false, 'expected the seeded share to resolve');
    assert_equals('Welcome Packet', $row['title'], 'unexpected title');
});

// ----------------------------------------------------------------
// Feature 1: Scheduled Publishing
// ----------------------------------------------------------------

echo "\n-- Feature 1: Scheduled Publishing\n";

test('document with no publish_at is live immediately', function () {
    $stmt = db()->prepare('SELECT * FROM documents WHERE title = ?');
    $stmt->execute(['Welcome Packet']);
    $doc = $stmt->fetch();
    assert_true($doc !== false, 'seeded doc not found');
    assert_true($doc['publish_at'] === null, 'expected publish_at to be null');
    assert_true(is_document_live($doc), 'expected doc to be live');
});

test('document with future publish_at is not yet live', function () {
    $future = date('Y-m-d H:i:s', strtotime('+1 hour'));
    $stmt   = db()->prepare('
        INSERT INTO documents (title, body, created_by, slug, publish_at)
        VALUES (?, ?, 1, ?, ?)
    ');
    $stmt->execute(['Future Doc', 'body', 'future-doc-test1', $future]);
    $docId = (int) db()->lastInsertId();

    $stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
    $stmt->execute([$docId]);
    $doc = $stmt->fetch();

    assert_true(!is_document_live($doc), 'expected future doc to not be live yet');
});

test('document with past publish_at is live', function () {
    $past = date('Y-m-d H:i:s', strtotime('-1 hour'));
    $stmt = db()->prepare('
        INSERT INTO documents (title, body, created_by, slug, publish_at)
        VALUES (?, ?, 1, ?, ?)
    ');
    $stmt->execute(['Past Doc', 'body', 'past-doc-test2', $past]);
    $docId = (int) db()->lastInsertId();

    $stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
    $stmt->execute([$docId]);
    $doc = $stmt->fetch();

    assert_true(is_document_live($doc), 'expected past-scheduled doc to be live');
});

test('publish_at is stored and retrieved correctly', function () {
    $target = '2099-12-31 23:59:00';
    $stmt   = db()->prepare('
        INSERT INTO documents (title, body, created_by, slug, publish_at)
        VALUES (?, ?, 1, ?, ?)
    ');
    $stmt->execute(['Far Future Doc', 'body', 'far-future-test3', $target]);
    $docId = (int) db()->lastInsertId();

    $stmt = db()->prepare('SELECT publish_at FROM documents WHERE id = ?');
    $stmt->execute([$docId]);
    $row = $stmt->fetch();

    assert_equals($target, $row['publish_at'], 'publish_at round-trip mismatch');
});

// Renamed from the misleading "scheduled doc share creates audit log entry":
// this test verifies the audit_log() helper correctly stores publish_at in the
// JSON details field. HTTP-layer coverage (that admin.php calls it) requires a
// separate integration test or manual verification.
test('audit_log helper stores publish_at and slug in details JSON', function () {
    $future = date('Y-m-d H:i:s', strtotime('+2 hours'));
    $slug   = 'audit-sched-test4';

    $stmt = db()->prepare('
        INSERT INTO documents (title, body, created_by, slug, publish_at)
        VALUES (?, ?, 1, ?, ?)
    ');
    $stmt->execute(['Audit Scheduled Doc', 'body', $slug, $future]);
    $docId = (int) db()->lastInsertId();

    audit_log('create', 'document', $docId, [
        'title'      => 'Audit Scheduled Doc',
        'slug'       => $slug,
        'publish_at' => $future,
    ]);

    $stmt = db()->prepare('
        SELECT details FROM audit_log
        WHERE entity_type = ? AND entity_id = ? AND action = ?
    ');
    $stmt->execute(['document', $docId, 'create']);
    $row = $stmt->fetch();

    assert_true($row !== false, 'audit log entry not found');
    $details = json_decode($row['details'], true);
    assert_equals($future, $details['publish_at'] ?? null, 'publish_at not in audit details');
    assert_equals($slug,   $details['slug']       ?? null, 'slug not in audit details');
});

// ----------------------------------------------------------------
// Feature 2: Human-Readable Document IDs
// ----------------------------------------------------------------

echo "\n-- Feature 2: Human-Readable Document IDs\n";

test('seeded document has a slug', function () {
    $stmt = db()->prepare('SELECT slug FROM documents WHERE title = ?');
    $stmt->execute(['Welcome Packet']);
    $doc = $stmt->fetch();

    assert_true($doc !== false, 'seeded doc not found');
    assert_true(!empty($doc['slug']), 'expected slug to be set');
});

test('generated slug matches expected format', function () {
    $slug = create_document_slug('My Test Document');
    assert_true(
        preg_match('/^[a-z0-9][a-z0-9-]*-[a-z0-9]{4}$/', $slug) === 1,
        'slug format invalid: ' . $slug
    );
});

test('slug derives from document title', function () {
    $slug = create_document_slug('Hello World');
    assert_true(
        str_starts_with($slug, 'hello-world-'),
        'expected slug to start with "hello-world-", got: ' . $slug
    );
});

test('long title is truncated at a word boundary not mid-character', function () {
    // 50-char title with clear word boundaries
    $slug = create_document_slug('This Is A Very Long Document Title That Exceeds Our Limit');
    $base = substr($slug, 0, strrpos($slug, '-'));  // strip 4-char suffix
    assert_true(
        !str_ends_with($base, '-'),
        'slug base should not end with a hyphen after truncation: ' . $base
    );
    assert_true(
        strlen($base) <= 40,
        'slug base exceeds 40 chars: ' . $base
    );
});

test('slug is unique — two identical titles get different slugs', function () {
    $slug1 = create_document_slug('Duplicate Title');
    $stmt  = db()->prepare('
        INSERT INTO documents (title, body, created_by, slug)
        VALUES (?, ?, 1, ?)
    ');
    $stmt->execute(['Duplicate Title', 'body', $slug1]);

    $slug2 = create_document_slug('Duplicate Title');
    // slug1 is in the DB (uncommitted but visible within same transaction),
    // so create_document_slug is guaranteed to return a different slug
    assert_true($slug1 !== $slug2, 'expected different slugs for duplicate titles');
});

test('document can be found by slug', function () {
    $stmt = db()->prepare('SELECT slug FROM documents WHERE title = ?');
    $stmt->execute(['Welcome Packet']);
    $doc  = $stmt->fetch();
    $slug = $doc['slug'];

    $stmt = db()->prepare('SELECT title FROM documents WHERE slug = ?');
    $stmt->execute([$slug]);
    $found = $stmt->fetch();

    assert_true($found !== false, 'slug lookup returned nothing');
    assert_equals('Welcome Packet', $found['title'], 'slug lookup returned wrong document');
});

test('slug survives a round-trip through urlencode/urldecode', function () {
    $slug    = create_document_slug('Hello World & Friends');
    $encoded = urlencode($slug);
    $decoded = urldecode($encoded);
    assert_equals($slug, $decoded, 'slug round-trip through URL encoding failed');
});

// ----------------------------------------------------------------
// Feature 3: Share by Name / Search
// ----------------------------------------------------------------

echo "\n-- Feature 3: Share by Name / Search\n";

test('search finds document by partial title (substring)', function () {
    $stmt = db()->prepare('
        SELECT title FROM documents WHERE title LIKE ? ORDER BY created_at
    ');
    $stmt->execute(['%Packet%']);
    $results = $stmt->fetchAll();

    assert_true(count($results) > 0, 'expected at least one result for "Packet"');
    $titles = array_column($results, 'title');
    assert_true(in_array('Welcome Packet', $titles, true), '"Welcome Packet" not in results');
});

test('search is case-insensitive for ASCII titles', function () {
    $stmt = db()->prepare('
        SELECT title FROM documents WHERE title LIKE ?
    ');
    $stmt->execute(['%packet%']);
    $results = $stmt->fetchAll();

    assert_true(count($results) > 0, 'lowercase "packet" should match "Welcome Packet"');
});

test('search returns no results for non-matching query', function () {
    $stmt = db()->prepare('
        SELECT id FROM documents WHERE title LIKE ?
    ');
    $stmt->execute(['%xyzzy_folio_nonexistent_9q%']);
    $results = $stmt->fetchAll();

    assert_equals(0, count($results), 'expected empty result for non-matching query');
});

// Fixed: previous version used LIKE '%' which tested raw SQL behaviour, not the
// admin.php code path. The else-branch in admin.php runs a plain query with no
// LIKE clause at all — this mirrors that exact query.
test('full document list returns all documents when no search is active', function () {
    $docs = db()->query('
        SELECT d.*, s.name AS creator_name
        FROM documents d
        JOIN staff s ON s.id = d.created_by
        ORDER BY d.created_at DESC
    ')->fetchAll();

    assert_true(count($docs) > 0, 'expected seeded documents to exist');
    $titles = array_column($docs, 'title');
    assert_true(in_array('Welcome Packet', $titles, true), '"Welcome Packet" missing from full list');
    // Because tests are transaction-isolated, this count equals exactly the seeded rows
    assert_equals(1, count($docs), 'expected exactly 1 seeded document');
});

// ----------------------------------------------------------------

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
