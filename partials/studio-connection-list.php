<?php
declare(strict_types=1);
?>
<?php if ($connectionStore === null): ?>
    <p>Private mailbox storage is unavailable on this deployment.</p>
<?php elseif ($connectionItems === []): ?>
    <p>No email sender connections yet.</p>
<?php else: ?>
    <ul class="mailbox-list">
    <?php foreach ($connectionItems as $connection): ?>
        <li><strong><?= e($connection['label']) ?></strong><span><?= e($connection['sender']) ?></span></li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
