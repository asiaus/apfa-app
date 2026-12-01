(() => {
    window.addEventListener('hashchange', () => location.reload());
    const token = location.hash.slice(1);
    const api = document.body.dataset.api;
    const status = document.getElementById('approval-status');
    const quote = document.getElementById('approval-quote');
    const form = document.getElementById('approval-form');
    const button = form.querySelector('button');
    async function request(action, data) {
        const response = await fetch(api + '/Guest/' + action, {
            method: 'POST', credentials: 'omit', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({token, ...data}),
        });
        const result = await response.json();
        if (!response.ok) { throw Object.assign(new Error(result.message), {status: response.status}); }
        return result.data;
    }
    function errorMessage(error) {
        return error.status === 410 ? 'This invitation expired. Ask the case owner to send a new link.'
            : error.message || 'The invitation could not be checked.';
    }
    if (!/^[A-Za-z0-9_-]{43}$/.test(token)) {
        status.textContent = 'Open the invitation link from your email.';
        return;
    }
    request('approvalPreview', {}).then(data => {
        const amount = new Intl.NumberFormat('en-IN', {style: 'currency', currency: 'INR', maximumFractionDigits: 2, minimumFractionDigits: 0});
        quote.textContent = data.weight_kg + ' kg · Quoted ' + amount.format(data.quote_inr);
        quote.hidden = false;
        form.hidden = false;
        status.textContent = 'Review the quote and submit your decision.';
    }).catch(error => { status.textContent = errorMessage(error); });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        button.disabled = true;
        try {
            const result = await request('approvalSubmit', {decision: document.getElementById('approval-decision').value,
                reason: document.getElementById('approval-reason').value});
            form.hidden = true;
            status.textContent = result.decision === 'approve'
                ? 'Approved. The quote was saved to the register.' : 'Declined. The quote was left out of the register.';
        } catch (error) {
            status.textContent = errorMessage(error);
            form.hidden = [404, 410].includes(error.status);
        } finally {
            button.disabled = false;
        }
    });
})();
