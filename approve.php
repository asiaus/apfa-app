<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'");
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Review parcel quote · APFA</title>
    <link rel="stylesheet" href="css/apfa.css">
    <link rel="stylesheet" href="css/container-11-runs.css">
    <link rel="stylesheet" href="css/container-12-variables.css">
    <link rel="stylesheet" href="css/container-14-studio.css">
    <script src="js/approve.js" defer></script>
</head>
<body class="run-tracker studio" data-api="<?= htmlspecialchars(apfa_api_base_url(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
<a class="studio-skip" href="#main">Skip to main content</a>
<main id="main" class="tracker-main guest-approval-main" tabindex="-1">
    <section class="tracker-card">
        <h1>Review parcel quote</h1>
        <p id="approval-status" role="status">Checking your invitation…</p>
        <p id="approval-quote" hidden></p>
        <form id="approval-form" class="studio-fields" hidden>
            <label for="approval-decision">Decision</label>
            <select id="approval-decision" required>
                <option value="">Choose a decision</option>
                <option value="approve">Approve</option>
                <option value="decline">Decline</option>
            </select>
            <label for="approval-reason">Reason (optional)</label>
            <textarea id="approval-reason" rows="3" maxlength="2000"></textarea>
            <div class="tracker-completion"><button type="submit" class="primary">Submit decision</button></div>
        </form>
    </section>
</main>
</body>
</html>
