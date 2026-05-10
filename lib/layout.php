<?php

function render_header(string $title, ?array $staff = null, string $body_class = ''): void {
    $main_class = $body_class !== '' ? 'container ' . $body_class : 'container';
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($title) ?> · Folio</title>
    <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
<nav class="nav">
    <div class="nav-inner">
        <a href="/admin.php" class="brand">
            <span class="brand-mark">F</span>
            Folio
        </a>
        <?php if ($staff): ?>
            <span class="nav-user">
                <strong><?= h($staff['name']) ?></strong>
                <span class="nav-sep">&middot;</span>
                <?= h($staff['email']) ?>
            </span>
        <?php endif ?>
    </div>
</nav>
<main class="<?= $main_class ?>">
    <?php
}

function render_footer(): void {
    ?>
</main>
</body>
</html>
    <?php
}
