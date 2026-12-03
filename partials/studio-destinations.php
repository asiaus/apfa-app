<?php
declare(strict_types=1);
?>
<?php if ($signOutUrl !== null): ?>
<form class="sign-out-form" method="post" action="<?= e($signOutUrl) ?>">
    <input type="hidden" name="csrf_token" value="<?= e($studioCsrf) ?>">
    <input type="hidden" name="action" value="logout">
    <button type="submit" id="sign-out">Sign out</button>
</form>
<?php endif; ?>
