<?php

date_default_timezone_set('America/Chicago');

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
    $stmt = db()->prepare('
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
    $slug = substr($slug, 0, 40);
    $slug = rtrim($slug, '-');
    if ($slug === '') {
        $slug = 'doc';
    }

    $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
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
    return $doc['publish_at'] === null || $doc['publish_at'] <= date('Y-m-d H:i:s');
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
