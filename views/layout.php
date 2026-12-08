<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title><?= e($title) ?> · DataResQ</title>
    <link rel="icon" href="data:,">
    <link rel="stylesheet" href="/assets/app.css">
    <script src="/assets/app.js" defer></script>
</head>
<body data-page="<?= e($page) ?>">
<?php if (!empty($_SESSION['user'])): ?>
<aside class="sidebar" aria-label="Main navigation">
    <a class="brand" href="<?= e(url('dashboard')) ?>"><span class="brand-icon">D</span>DataResQ<span class="brand-dot">.</span></a>
    <p class="sidebar-caption">DATABASE WORKSPACE</p>
    <nav>
        <?php foreach (['dashboard' => ['◈', 'Overview'], 'databases' => ['▤', 'Databases'], 'backup' => ['↑', 'Create backup'],
            'restore' => ['↶', 'Restore'], 'history' => ['◷', 'History'], 'reports' => ['▥', 'Reports'], 'settings' => ['⚙', 'Configuration']] as $key => [$icon, $label]): ?>
            <a href="<?= e(url($key)) ?>" class="nav-link <?= $page === $key ? 'active' : '' ?>" <?= $page === $key ? 'aria-current="page"' : '' ?>>
                <span class="nav-icon" aria-hidden="true"><?= e($icon) ?></span><?= e($label) ?>
                <?php if (in_array($key, ['restore', 'reports'], true)): ?><span class="nav-tag">Later</span><?php endif ?>
            </a>
        <?php endforeach ?>
    </nav>
    <div class="sidebar-bottom"><span class="local-dot"></span> Local dissertation workspace<p>Milestone 1 · Backup management</p></div>
</aside>
<div class="workspace">
    <header class="topbar"><span>Workspace <span class="breadcrumb">/ <?= e($title) ?></span></span>
        <div class="account"><span class="avatar"><?= e(strtoupper(substr($_SESSION['user']['name'], 0, 1))) ?></span><span><?= e($_SESSION['user']['name']) ?></span>
            <form method="post" action="<?= e(url($page)) ?>"><input type="hidden" name="csrf" value="<?= e(\DataResQ\Security::csrfToken()) ?>"><input type="hidden" name="action" value="logout"><button class="text-button" type="submit">Sign out</button></form>
        </div>
    </header>
    <main id="main-content">
        <?php if ($flash): ?><div class="alert success" role="status"><?= e($flash) ?></div><?php endif ?>
        <?php if ($error): ?><div class="alert error" role="alert"><?= e($error) ?></div><?php endif ?>
        <?= $content ?>
    </main>
    <footer>DataResQ · Database Backup & Restore Management <span>Times shown in <?= e($config->get('APP_TIMEZONE', 'Asia/Kolkata')) ?></span></footer>
</div>
<?php else: ?>
<main class="login-page"><?= $content ?></main>
<?php endif ?>
</body>
</html>
