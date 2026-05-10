<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/layout.php';

$staff    = current_staff();
$docParam = trim($_GET['doc'] ?? '');

// Accept either a slug (non-numeric) or a legacy integer ID
if ($docParam !== '' && !ctype_digit($docParam)) {
    $stmt = db()->prepare('SELECT * FROM documents WHERE slug = ?');
    $stmt->execute([$docParam]);
} else {
    $stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
    $stmt->execute([(int) $docParam]);
}
$doc = $stmt->fetch();

if (!$doc) {
    http_response_code(404);
    render_header('Not found', $staff);
    ?>
    <div class="banner banner-error">Document not found.</div>
    <p><a href="/admin.php" class="back-link">&larr; back to admin</a></p>
    <?php
    render_footer();
    exit;
}

$error         = null;
$created_token = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $email = trim($_POST['email'] ?? '');
    if ($email === '') {
        $error = 'Recipient email is required.';
    } else {
        $token = random_token();
        $stmt  = db()->prepare('
            INSERT INTO shares (document_id, token, recipient_email)
            VALUES (?, ?, ?)
        ');
        $stmt->execute([$doc['id'], $token, $email]);
        $shareId = (int) db()->lastInsertId();

        audit_log('create', 'share', $shareId, [
            'document_id'     => $doc['id'],
            'slug'            => $doc['slug'],
            'recipient_email' => $email,
        ]);

        $created_token = $token;
    }
}

render_header('Share · ' . $doc['title'], $staff);
?>

<a href="/admin.php" class="back-link">&larr; back to admin</a>

<h1 class="page-title">Share &ldquo;<?= h($doc['title']) ?>&rdquo;</h1>
<p class="page-subtitle">Generate a share link for a recipient.</p>

<?php if ($doc['slug']): ?>
    <p class="meta">
        Document ID: <code class="inline-code"><?= h($doc['slug']) ?></code>
    </p>
<?php endif ?>

<?php if (!is_document_live($doc)): ?>
    <div class="banner banner-warn">
        <strong>Scheduled document</strong> &mdash; recipients will see a &ldquo;not yet
        available&rdquo; message until
        <strong><?= h(date('F j, Y \a\t g:i A', strtotime($doc['publish_at']))) ?></strong>.
    </div>
<?php endif ?>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<?php if ($created_token): ?>
    <div class="banner banner-success">
        Share link ready:
        <code>http://<?= h($_SERVER['HTTP_HOST']) ?>/view.php?token=<?= h($created_token) ?></code>
    </div>
<?php endif ?>

<section class="card">
    <h2 class="card-title">Create share link</h2>
    <form method="post">
        <?= csrf_field() ?>
        <div class="form-field">
            <label for="email">Recipient email</label>
            <input type="email" id="email" name="email" required>
        </div>
        <button type="submit" class="btn">Generate link</button>
    </form>
</section>

<?php render_footer(); ?>
