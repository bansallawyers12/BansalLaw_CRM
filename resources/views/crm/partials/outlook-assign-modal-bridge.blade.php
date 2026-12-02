{{-- Assign bridge: works when matter field is hidden for leads with no matters (even if cached outlook_emails.js lags). --}}
<script>
(function () {
    function assignModalAllowsWithoutMatter() {
        var modal = document.getElementById('assignSyncedEmailModal');
        if (modal && modal.dataset.allowWithoutMatter === '1') {
            return true;
        }
        var matterField = document.getElementById('assignMatterField');
        if (matterField && !matterField.hidden) {
            return false;
        }
        var hint = document.getElementById('assignClientHint');
        if (hint && hint.textContent && hint.textContent.indexOf('assign without a matter') !== -1) {
            return true;
        }
        return false;
    }

    function readResolvedClientId() {
        var hidden = document.getElementById('assignResolvedClientId');
        if (hidden && hidden.value) {
            var fromHidden = parseInt(hidden.value, 10);
            if (!isNaN(fromHidden) && fromHidden > 0) {
                return fromHidden;
            }
        }
        var card = document.getElementById('assignSelectedClient');
        if (card && !card.hidden && card.dataset && card.dataset.clientId) {
            var fromCard = parseInt(card.dataset.clientId, 10);
            if (!isNaN(fromCard) && fromCard > 0) {
                return fromCard;
            }
        }
        var select = document.getElementById('assignClientId');
        if (select && select.tomselect) {
            var value = select.tomselect.getValue();
            var opt = select.tomselect.options[value] || {};
            if (opt.cid != null && opt.cid !== '') {
                var fromOpt = parseInt(opt.cid, 10);
                if (!isNaN(fromOpt) && fromOpt > 0) {
                    return fromOpt;
                }
            }
        }
        return null;
    }

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function attachAssignBridge() {
        var btn = document.getElementById('assignEmailConfirmBtn');
        if (!btn || btn.dataset.assignBridgeV3 === '1') {
            return;
        }
        btn.dataset.assignBridgeV3 = '1';

        btn.addEventListener('click', function (event) {
            if (!assignModalAllowsWithoutMatter()) {
                return;
            }
            var emailLogInput = document.getElementById('assignEmailLogId');
            var emailLogId = emailLogInput ? parseInt(emailLogInput.value, 10) : 0;
            var clientId = readResolvedClientId();
            if (!emailLogId || !clientId) {
                event.preventDefault();
                event.stopImmediatePropagation();
                if (typeof crmToast === 'function') {
                    crmToast(!clientId
                        ? 'Please select a client.'
                        : 'Select an email first.', 'warning');
                }
                return;
            }

            var container = document.getElementById('outlookContainer');
            var assignUrl = container ? container.getAttribute('data-assign-email-url') : '';
            if (!assignUrl) {
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();

            btn.disabled = true;
            var originalHtml = btn.innerHTML;
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Assigning...';

            fetch(assignUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    email_log_id: emailLogId,
                    client_id: clientId,
                    client_matter_id: 0
                })
            }).then(function (response) {
                return response.json().catch(function () {
                    return {};
                }).then(function (data) {
                    return { ok: response.ok, data: data };
                });
            }).then(function (result) {
                if (result.ok && result.data && result.data.success) {
                    if (typeof crmToast === 'function') {
                        crmToast(result.data.message || 'Email assigned successfully.', 'success');
                    }
                    var modalEl = document.getElementById('assignSyncedEmailModal');
                    if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                        var instance = bootstrap.Modal.getInstance(modalEl);
                        if (instance) {
                            instance.hide();
                        }
                    }
                    if (typeof window.crmAfterUnassignedEmailAssigned === 'function') {
                        window.crmAfterUnassignedEmailAssigned(emailLogId);
                    } else {
                        window.location.reload();
                    }
                    return;
                }
                var message = (result.data && result.data.message)
                    ? result.data.message
                    : 'Could not assign this email.';
                if (typeof crmToast === 'function') {
                    crmToast(message, 'warning');
                }
            }).catch(function () {
                if (typeof crmToast === 'function') {
                    crmToast('Could not assign this email. Try again.', 'error');
                }
            }).finally(function () {
                btn.disabled = false;
                btn.innerHTML = originalHtml;
            });
        }, true);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', attachAssignBridge);
    } else {
        attachAssignBridge();
    }
})();
</script>