<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/layout.php';

$staff = current_staff();
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $title      = trim($_POST['title'] ?? '');
    $body       = trim($_POST['body'] ?? '');
    $raw_pub    = trim($_POST['publish_at'] ?? '');
    $publish_at = null;

    if ($title === '' || $body === '') {
        $error = 'Title and body are required.';
    } else {
        if ($raw_pub !== '') {
            // datetime-local sends "2026-05-15T14:30" — normalize to SQL-comparable string
            $dt = DateTime::createFromFormat('Y-m-d\TH:i', $raw_pub);
            if (!$dt) {
                $error = 'Invalid publish date.';
            } else {
                $publish_at = $dt->format('Y-m-d H:i:s');
            }
        }

        if (!$error) {
            $slug = create_document_slug($title);
            $stmt = db()->prepare('
                INSERT INTO documents (title, body, created_by, slug, publish_at)
                VALUES (?, ?, ?, ?, ?)
            ');
            $stmt->execute([$title, $body, $staff['id'], $slug, $publish_at]);
            $docId = (int) db()->lastInsertId();

            audit_log('create', 'document', $docId, [
                'title'      => $title,
                'slug'       => $slug,
                'publish_at' => $publish_at,
            ]);

            header('Location: /admin.php?created=' . $docId);
            exit;
        }
    }
}

$q = trim($_GET['q'] ?? '');

if ($q !== '') {
    $stmt = db()->prepare('
        SELECT d.*, s.name AS creator_name
        FROM documents d
        JOIN staff s ON s.id = d.created_by
        WHERE d.title LIKE ?
        ORDER BY d.created_at DESC
    ');
    $stmt->execute(['%' . $q . '%']);
} else {
    $stmt = db()->query('
        SELECT d.*, s.name AS creator_name
        FROM documents d
        JOIN staff s ON s.id = d.created_by
        ORDER BY d.created_at DESC
    ');
}

$docs = $stmt->fetchAll();

render_header('Admin', $staff);
?>

<h1 class="page-title">Admin</h1>
<p class="page-subtitle">Create documents and generate share links for recipients.</p>

<?php if (!empty($_GET['created'])): ?>
    <div class="banner banner-success">Document #<?= (int) $_GET['created'] ?> created.</div>
<?php endif ?>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<section class="card">
    <h2 class="card-title">New document</h2>
    <form method="post">
        <?= csrf_field() ?>
        <div class="form-field">
            <label for="title">Title</label>
            <input type="text" id="title" name="title" required
                   value="<?= h($_POST['title'] ?? '') ?>">
        </div>
        <div class="form-field">
            <label for="body">Body</label>
            <textarea id="body" name="body" required><?= h($_POST['body'] ?? '') ?></textarea>
        </div>
        <div class="form-field">
            <label for="publish_at">
                Publish at
                <span class="label-hint">optional &mdash; leave blank to publish immediately</span>
            </label>
            <input type="datetime-local" id="publish_at" name="publish_at"
                   value="<?= h($_POST['publish_at'] ?? '') ?>">
        </div>
        <button type="submit" class="btn">Create document</button>
    </form>
</section>

<section class="card">
    <div class="card-header-row">
        <h2 class="card-title">Documents</h2>
        <form method="get" class="search-form" role="search">
            <input type="search" name="q" class="search-input"
                   placeholder="Search by title&hellip;"
                   value="<?= h($q) ?>"
                   aria-label="Search documents">
            <button type="submit" class="btn btn-sm">Search</button>
            <?php if ($q !== ''): ?>
                <a href="/admin.php" class="btn-link">Clear</a>
            <?php endif ?>
        </form>
    </div>

    <?php if ($q !== ''): ?>
        <p class="search-meta">
            <?= count($docs) ?> result<?= count($docs) !== 1 ? 's' : '' ?>
            for <strong><?= h($q) ?></strong>
        </p>
    <?php endif ?>

    <?php if (empty($docs)): ?>
        <p class="empty">
            <?= $q !== '' ? 'No documents match your search.' : 'No documents yet.' ?>
        </p>
    <?php else: ?>
        <table class="data">
            <thead>
                <tr>
                    <th>Document</th>
                    <th>Creator</th>
                    <th>Created</th>
                    <th>Publishes</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($docs as $d): ?>
                    <?php $live = is_document_live($d); ?>
                    <tr>
                        <td>
                            <div class="doc-title-row">
                                <span class="badge <?= $live ? 'badge-live' : 'badge-scheduled' ?>">
                                    <?= $live ? 'Live' : 'Scheduled' ?>
                                </span>
                                <?= h($d['title']) ?>
                            </div>
                            <?php if ($d['slug']): ?>
                                <div class="doc-slug"><?= h($d['slug']) ?></div>
                            <?php endif ?>
                        </td>
                        <td><?= h($d['creator_name']) ?></td>
                        <td class="col-muted"><?= h($d['created_at']) ?></td>
                        <td class="col-muted">
                            <?php if ($d['publish_at']): ?>
                                <?= h(date('M j, Y g:i A', strtotime($d['publish_at']))) ?>
                            <?php else: ?>
                                Immediately
                            <?php endif ?>
                        </td>
                        <td>
                            <?php
                            $doc_ref = $d['slug']
                                ? urlencode($d['slug'])
                                : (int) $d['id'];
                            ?>
                            <a href="/share.php?doc=<?= $doc_ref ?>" class="btn-link">
                                Create share &rarr;
                            </a>
                        </td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
</section>

<?php render_footer(); ?>
