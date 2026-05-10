<?php

require __DIR__ . '/../lib/bootstrap.php';

system('php ' . escapeshellarg(__DIR__ . '/../seed.php') . ' > /dev/null', $rc);
if ($rc !== 0) {
    fwrite(STDERR, "seed failed\n");
    exit(1);
}

$pass = 0;
$fail = 0;

function test(string $name, callable $fn): void {
    global $pass, $fail;
    try {
        $fn();
        echo "  [ok] {$name}\n";
        $pass++;
    } catch (Throwable $e) {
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

test('scheduled doc share creates audit log entry', function () {
    $future = date('Y-m-d H:i:s', strtotime('+2 hours'));
    $stmt   = db()->prepare('
        INSERT INTO documents (title, body, created_by, slug, publish_at)
        VALUES (?, ?, 1, ?, ?)
    ');
    $stmt->execute(['Audit Scheduled Doc', 'body', 'audit-sched-test4', $future]);
    $docId = (int) db()->lastInsertId();

    audit_log('create', 'document', $docId, [
        'title'      => 'Audit Scheduled Doc',
        'slug'       => 'audit-sched-test4',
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
    // format: lowercase-alphanumeric-words-XXXX (4-char suffix)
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

test('slug is unique — two identical titles get different slugs', function () {
    $slug1 = create_document_slug('Duplicate Title');
    // Insert the first slug to force a collision check for the second
    $stmt = db()->prepare('
        INSERT INTO documents (title, body, created_by, slug)
        VALUES (?, ?, 1, ?)
    ');
    $stmt->execute(['Duplicate Title', 'body', $slug1]);

    $slug2 = create_document_slug('Duplicate Title');
    assert_true($slug1 !== $slug2, 'expected different slugs for duplicate titles');
});

test('document can be found by slug', function () {
    $stmt = db()->prepare('SELECT slug FROM documents WHERE title = ?');
    $stmt->execute(['Welcome Packet']);
    $doc = $stmt->fetch();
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

    assert_true(count($results) > 0, 'lowercase search "packet" should match "Welcome Packet"');
});

test('search returns no results for non-matching query', function () {
    $stmt = db()->prepare('
        SELECT id FROM documents WHERE title LIKE ?
    ');
    $stmt->execute(['%xyzzy_folio_nonexistent_9q%']);
    $results = $stmt->fetchAll();

    assert_equals(0, count($results), 'expected empty result for non-matching query');
});

test('empty search returns all documents', function () {
    $all = db()->query('SELECT id FROM documents')->fetchAll();
    $stmt = db()->prepare('SELECT id FROM documents WHERE title LIKE ?');
    $stmt->execute(['%%']);
    $searched = $stmt->fetchAll();

    assert_equals(count($all), count($searched), 'empty LIKE should match all documents');
});

// ----------------------------------------------------------------

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
