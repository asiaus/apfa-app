<?php
declare(strict_types=1);
?>
<?php if ($runLink !== null || $integrationLink !== null || $adminLink !== null): ?>
<div class="studio-destinations">
    <?php foreach (['Runs / My Tasks' => $runLink, 'My Integrations' => $integrationLink, 'Super Process Admin' => $adminLink] as $label => $url): ?>
        <?php if ($url !== null): ?><a href="<?= e($url) ?>"<?= $activeDestination === $label ? ' aria-current="page"' : '' ?>><?= e($label) ?></a><?php endif; ?>
    <?php endforeach; ?>
</div>
<?php endif; ?>
<?php if ($signOutUrl !== null): ?>
<form class="sign-out-form" method="post" action="<?= e($signOutUrl) ?>">
    <input type="hidden" name="csrf_token" value="<?= e($studioCsrf) ?>">
    <input type="hidden" name="action" value="logout">
    <button type="submit" id="sign-out">Sign out</button>
</form>
<?php endif; ?>
