<?php
declare(strict_types=1);
?>
<dialog id="node-inspector" aria-labelledby="node-inspector-heading">
    <header class="inspector-header">
        <h2 id="node-inspector-heading">Step inspector</h2>
        <button type="button" id="inspector-close" autofocus>Close</button>
    </header>
    <dl class="inspector-details">
        <div><dt>Title</dt><dd id="inspector-title"></dd></div>
        <div><dt>Node Key</dt><dd id="inspector-key"></dd></div>
        <div><dt>Type</dt><dd id="inspector-type"></dd></div>
    </dl>
    <form id="inspector-form">
        <label for="inspector-role">Swim-Lane Role (<code>role_key</code>)</label>
        <input id="inspector-role" type="text" autocomplete="off" maxlength="64"
            <?= $readOnly ? 'readonly' : 'list="inspector-role-options" aria-describedby="inspector-role-help" pattern="[A-Za-z0-9_.:\-]{1,64}"' ?>>
        <p id="inspector-role-label" class="inspector-help" aria-live="polite" hidden></p>
        <?php if (!$readOnly): ?>
            <datalist id="inspector-role-options"></datalist>
            <p id="inspector-role-help" class="inspector-help">Choose a suggested key or enter a custom key using letters, digits, dots, underscores, colons, or hyphens.</p>
            <p id="inspector-catalog-status" class="inspector-help" role="status"></p>
            <div class="inspector-buttons">
                <button type="submit" class="inspector-apply">Apply role</button>
                <button type="button" id="inspector-clear">Clear role (Unassigned)</button>
            </div>
        <?php else: ?>
            <p class="inspector-help">Read-only version</p>
        <?php endif; ?>
    </form>
    <form id="inspector-email-action" hidden>
        <fieldset <?= $readOnly ? 'disabled' : '' ?>>
            <legend>Send email and wait for response</legend>
            <label for="approval-sender">Sender mailbox</label>
            <select id="approval-sender" aria-describedby="approval-sender-status">
                <option value="">Choose a sender</option>
                <?php foreach ($emailSenders as $sender): ?>
                    <option value="<?= e($sender['id']) ?>"><?= e($sender['label'] . ' · ' . $sender['sender']) ?></option>
                <?php endforeach; ?>
            </select>
            <p><a href="<?= e($integrations) ?>">Manage sender mailboxes in My Integrations</a></p>
            <label for="approval-recipient-key">Recipient email variable</label>
            <input id="approval-recipient-key" maxlength="64" placeholder="approver_email">
            <p class="inspector-help">Use a manual decision. The Yes branch saves a local record and ends. The No branch goes to End.</p>
            <p id="approval-sender-status" role="status"></p>
            <?php if (!$readOnly): ?><button type="submit" class="inspector-apply">Apply email action</button><?php endif; ?>
        </fieldset>
    </form>
    <form id="inspector-action" hidden>
        <fieldset <?= $readOnly ? 'disabled' : '' ?>>
            <legend>Action</legend>
            <label for="webhook-action">Action type</label>
            <select id="webhook-action" aria-describedby="webhook-action-status">
                <option value="">No automatic action configured here</option>
                <option value="webhook">Call webhook</option>
                <option value="local_record">Save local record</option>
            </select>
            <p id="webhook-action-status" class="inspector-help" role="status"></p>
            <p id="webhook-preserved" class="inspector-help" hidden>Other hook settings on this step are preserved.</p>
            <div id="webhook-fields" hidden>
                <div id="webhook-endpoint">
                <label for="webhook-method">HTTP method</label>
                <select id="webhook-method" aria-describedby="webhook-method-error">
                    <option>POST</option><option>GET</option><option>PUT</option><option>PATCH</option>
                </select>
                <p id="webhook-method-error" class="inspector-help" aria-live="polite"></p>
                <label for="webhook-url">Endpoint URL</label>
                <input id="webhook-url" type="text" inputmode="url" maxlength="2048" aria-describedby="webhook-url-error">
                <p id="webhook-url-error" class="inspector-help" aria-live="polite"></p>
                </div>
                <label for="webhook-inputs">Fields to send</label>
                <textarea id="webhook-inputs" rows="2" aria-describedby="webhook-inputs-help webhook-inputs-error"></textarea>
                <p id="webhook-inputs-help" class="inspector-help">Enter one context key per line. GET sends these as query parameters.</p>
                <p id="webhook-inputs-error" class="inspector-help" aria-live="polite"></p>
                <div id="webhook-response">
                <label for="webhook-outputs">Response fields to save</label>
                <textarea id="webhook-outputs" rows="2" aria-describedby="webhook-outputs-help webhook-outputs-error"></textarea>
                <p id="webhook-outputs-help" class="inspector-help">To save Quoted price, enter <code>context.quote_inr = quote_inr</code>.</p>
                <p id="webhook-outputs-error" class="inspector-help" aria-live="polite"></p>
                </div>
                <div id="local-record-output" hidden>
                    <label for="local-record-key">Save record ID as</label>
                    <input id="local-record-key" maxlength="64" aria-describedby="local-record-key-error">
                    <p id="local-record-key-error" class="inspector-help" aria-live="polite"></p>
                </div>
            </div>
            <?php if (!$readOnly): ?>
                <button type="submit" class="inspector-apply">Apply action</button>
            <?php endif; ?>
        </fieldset>
    </form>
</dialog>
