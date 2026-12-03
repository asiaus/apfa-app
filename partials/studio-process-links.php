<?php
declare(strict_types=1);
?>
<h2>Your processes</h2>
<?php if ($studioProcesses !== []): ?>
<div class="studio-rail-processes" role="group" aria-label="Your processes">
    <?php foreach ($studioProcesses as $process): ?>
        <a href="<?= e($studioProcessBase . $process['id']) ?>"<?= $studioSelectedProcess === $process['id'] ? ' aria-current="page"' : '' ?>><?= e($process['name']) ?></a>
    <?php endforeach; ?>
</div>
<?php endif; ?>
