<section class="login-story">
    <a class="brand" href="<?= e(url('login')) ?>"><span class="brand-icon">D</span>DataResQ<span class="brand-dot">.</span></a>
    <div><span class="eyebrow">DATABASE BACKUP MANAGEMENT</span><h1>A clearer view<br>of your backups.</h1><p>Discover your databases, create verified full backups, and keep every operation in one place.</p>
        <div class="story-features"><span>01 &nbsp; Select your database</span><span>02 &nbsp; Create a full backup</span><span>03 &nbsp; Review verification & history</span></div>
    </div>
    <small>One workspace. A traceable backup history.</small>
</section>
<section class="login-panel"><div class="login-card">
    <span class="pill">LOCAL WORKSPACE</span><h2>Welcome back</h2><p class="muted">Sign in to manage your SQL Server backups.</p>
    <?php if ($error): ?><div class="alert error" role="alert"><?= e($error) ?></div><?php endif ?>
    <?php if (!$config->configured()): ?><div class="alert info">First run? Follow README.md to configure SQL Server and create your administrator account.</div><?php endif ?>
    <form method="post" action="<?= e(url('login')) ?>" class="stack">
        <input type="hidden" name="csrf" value="<?= e(\DataResQ\Security::csrfToken()) ?>">
        <input type="hidden" name="action" value="login">
        <label for="email">Email address</label><input id="email" name="email" type="email" maxlength="254" autocomplete="username" placeholder="you@example.com" required>
        <label for="password">Password</label><input id="password" name="password" type="password" maxlength="256" autocomplete="current-password" required>
        <button class="button primary full-width" type="submit">Sign in <span aria-hidden="true">→</span></button>
    </form>
    <p class="login-note">Administrator accounts are created locally using the setup command. There is no default password.</p>
</div></section>
