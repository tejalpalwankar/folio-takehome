<?php

date_default_timezone_set('America/Chicago');

// Start session before any output so csrf_token() never triggers
// "headers already sent". CLI (seed, tests) is skipped automatically.
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    session_start();
}

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $path = __DIR__ . '/../db.sqlite';
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    return $pdo;
}

function current_staff(): array {
    $stmt = db()->prepare('SELECT * FROM staff WHERE id = 1');
    $stmt->execute();
    $row = $stmt->fetch();
    if (!$row) {
        throw new RuntimeException('No staff row #1 found. Did you run `php seed.php`?');
    }
    return $row;
}

function audit_log(string $action, string $entity_type, int $entity_id, array $details = []): void {
    $staff = current_staff();
    $stmt  = db()->prepare('
        INSERT INTO audit_log (staff_id, action, entity_type, entity_id, details)
        VALUES (?, ?, ?, ?, ?)
    ');
    $stmt->execute([
        $staff['id'],
        $action,
        $entity_type,
        $entity_id,
        json_encode($details),
    ]);
}

function random_token(int $bytes = 16): string {
    return bin2hex(random_bytes($bytes));
}

function generate_slug(string $title): string {
    $slug = strtolower($title);
    $slug = preg_replace('/[^a-z0-9\s-]/', '', $slug);
    $slug = trim(preg_replace('/[\s-]+/', '-', $slug), '-');

    if (strlen($slug) > 40) {
        $slug     = substr($slug, 0, 40);
        // prefer a clean word boundary; fall back to hard cut if title is one long word
        $at_word  = (string) preg_replace('/-[^-]*$/', '', $slug);
        $slug     = $at_word !== '' ? $at_word : rtrim($slug, '-');
    }

    $slug = $slug !== '' ? $slug : 'doc';

    $chars  = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $suffix = '';
    for ($i = 0; $i < 4; $i++) {
        $suffix .= $chars[random_int(0, 35)];
    }

    return $slug . '-' . $suffix;
}

function create_document_slug(string $title): string {
    for ($i = 0; $i < 10; $i++) {
        $slug = generate_slug($title);
        $stmt = db()->prepare('SELECT id FROM documents WHERE slug = ?');
        $stmt->execute([$slug]);
        if (!$stmt->fetch()) {
            return $slug;
        }
    }
    throw new RuntimeException('Failed to generate a unique slug after 10 attempts');
}

function is_document_live(array $doc): bool {
    // publish_at is stored in America/Chicago time (from the datetime-local input).
    // date() here uses the same timezone via date_default_timezone_set above.
    // If that config ever changes, this comparison breaks silently — keep both in sync.
    return $doc['publish_at'] === null || $doc['publish_at'] <= date('Y-m-d H:i:s');
}

// --- CSRF protection --------------------------------------------------
// Guards all staff POST actions against cross-site request forgery.
// CLI (seed, tests) is skipped automatically via PHP_SAPI check.

function csrf_token(): string {
    if (PHP_SAPI === 'cli') return '';
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = random_token(32);
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string {
    if (PHP_SAPI === 'cli') return '';
    return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';
}

function csrf_verify(): void {
    if (PHP_SAPI === 'cli' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
    $token    = $_POST['_csrf'] ?? '';
    $expected = csrf_token();
    if (!hash_equals($expected, $token)) {
        http_response_code(403);
        echo '<!doctype html><html lang="en"><body>'
           . '<p>403 &mdash; request could not be verified. Go back and try again.</p>'
           . '</body></html>';
        exit;
    }
}

// --- Output escaping --------------------------------------------------

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
