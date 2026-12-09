'use strict';
// The secret stays in the fragment until the customer explicitly continues.
const linkToken = window.location.hash.slice(1);
if (/^[a-f0-9]{64}$/.test(linkToken)) {
    const confirmation = document.getElementById('open-link');
    confirmation.querySelector('input[name="token"]').value = linkToken;
    window.history.replaceState(null, '', window.location.pathname);
    document.getElementById('request-link').hidden = true;
    confirmation.hidden = false;
    confirmation.querySelector('button').focus();
}
