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

render_header('Admin', $staff, 'container-wide');
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Documents</h1>
        <p class="page-subtitle">Create documents and share them with recipients via secure links.</p>
    </div>
</div>

<?php if (!empty($_GET['created'])): ?>
    <div class="banner banner-success">Document #<?= (int) $_GET['created'] ?> created successfully.</div>
<?php endif ?>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<div class="admin-layout">

    <section class="card create-form-card">
        <h2 class="card-title">New document</h2>
        <form method="post">
            <?= csrf_field() ?>
            <div class="form-field">
                <label for="title">Title</label>
                <input type="text" id="title" name="title" placeholder="e.g. Welcome Packet" required
                       value="<?= h($_POST['title'] ?? '') ?>">
            </div>
            <div class="form-field">
                <label for="body">Body</label>
                <textarea id="body" name="body" placeholder="Document content&hellip;" required><?= h($_POST['body'] ?? '') ?></textarea>
            </div>
            <div class="form-field">
                <div class="label-row">
                    <label for="publish_at">Publish at</label>
                    <span class="tag-optional">optional</span>
                </div>
                <input type="datetime-local" id="publish_at" name="publish_at"
                       value="<?= h($_POST['publish_at'] ?? '') ?>">
                <p class="field-hint">Leave blank to make the document available immediately.</p>
            </div>
            <button type="submit" class="btn btn-full">Create document</button>
        </form>
    </section>

    <section class="card doc-list-card">
        <div class="card-header-row">
            <h2 class="card-title">All documents</h2>
            <form method="get" class="search-form" role="search">
                <div class="search-wrap">
                    <svg class="search-icon" xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                    <input type="search" name="q" class="search-input"
                           placeholder="Search documents&hellip;"
                           value="<?= h($q) ?>"
                           aria-label="Search documents">
                </div>
                <button type="submit" class="btn btn-sm">Search</button>
                <?php if ($q !== ''): ?>
                    <a href="/admin.php" class="btn-link">Clear</a>
                <?php endif ?>
            </form>
        </div>

        <?php if ($q !== ''): ?>
            <p class="search-meta">
                <?= count($docs) === 0 ? 'No results' : count($docs) . ' result' . (count($docs) !== 1 ? 's' : '') ?>
                for <strong>&ldquo;<?= h($q) ?>&rdquo;</strong>
            </p>
        <?php endif ?>

        <?php if (empty($docs)): ?>
            <div class="empty-state">
                <p><?= $q !== '' ? 'No documents match your search.' : 'No documents yet. Create one above.' ?></p>
            </div>
        <?php else: ?>
            <table class="data doc-table">
                <colgroup>
                    <col class="col-doc">
                    <col class="col-creator">
                    <col class="col-created">
                    <col class="col-publishes">
                    <col class="col-action">
                </colgroup>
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
                            <td class="td-doc">
                                <div class="doc-title-row">
                                    <span class="badge <?= $live ? 'badge-live' : 'badge-scheduled' ?>">
                                        <?= $live ? 'Live' : 'Scheduled' ?>
                                    </span>
                                    <span class="doc-title"><?= h($d['title']) ?></span>
                                </div>
                                <?php if ($d['slug']): ?>
                                    <div class="doc-slug"><?= h($d['slug']) ?></div>
                                <?php endif ?>
                            </td>
                            <td><?= h($d['creator_name']) ?></td>
                            <td class="col-muted"><?= h(date('M j, Y', strtotime($d['created_at']))) ?></td>
                            <td class="col-muted">
                                <?php if ($d['publish_at']): ?>
                                    <span class="publish-date"><?= h(date('M j, Y', strtotime($d['publish_at']))) ?></span>
                                    <span class="publish-time"><?= h(date('g:i A', strtotime($d['publish_at']))) ?></span>
                                <?php else: ?>
                                    <span class="text-muted">Now</span>
                                <?php endif ?>
                            </td>
                            <td class="td-action">
                                <?php $doc_ref = $d['slug'] ? urlencode($d['slug']) : (int) $d['id']; ?>
                                <a href="/share.php?doc=<?= $doc_ref ?>" class="btn-action">
                                    Share <span aria-hidden="true">&rarr;</span>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        <?php endif ?>
    </section>

</div>

<?php render_footer(); ?>
