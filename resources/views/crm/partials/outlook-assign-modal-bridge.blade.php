{{-- crm-assign-bridge-v4: matterless assign when production still caches legacy outlook_emails.js --}}
<script>
(function () {
    var BRIDGE_FLAG = 'assignBridgeV4';

    function matterlessAssignMode() {
        var modal = document.getElementById('assignSyncedEmailModal');
        if (modal && modal.dataset.allowWithoutMatter === '1') {
            return true;
        }
        var hint = document.getElementById('assignClientHint');
        if (hint && hint.textContent && hint.textContent.indexOf('assign without a matter') !== -1) {
            return true;
        }
        var matterField = document.getElementById('assignMatterField');
        var clientCard = document.getElementById('assignSelectedClient');
        if (matterField && matterField.hidden && clientCard && !clientCard.hidden) {
            return true;
        }
        return false;
    }

    function extractClientIdFromTomSelectValue(value, ts) {
        if (!value) {
            return null;
        }
        var opt = ts && ts.options ? (ts.options[value] || null) : null;
        if (opt && opt.cid != null && opt.cid !== '') {
            var fromCid = parseInt(opt.cid, 10);
            if (!isNaN(fromCid) && fromCid > 0) {
                return fromCid;
            }
        }
        var trimmed = String(value).trim();
        if (/^\d+$/.test(trimmed)) {
            var numeric = parseInt(trimmed, 10);
            if (!isNaN(numeric) && numeric > 0) {
                return numeric;
            }
        }
        return null;
    }

    function syncResolvedClientIdFromUi() {
        var hidden = document.getElementById('assignResolvedClientId');
        var select = document.getElementById('assignClientId');
        var card = document.getElementById('assignSelectedClient');
        var ts = select && select.tomselect ? select.tomselect : null;
        var resolved = null;

        if (hidden && hidden.value) {
            var fromHidden = parseInt(hidden.value, 10);
            if (!isNaN(fromHidden) && fromHidden > 0) {
                resolved = fromHidden;
            }
        }
        if (!resolved && card && card.dataset && card.dataset.clientId) {
            var fromCard = parseInt(card.dataset.clientId, 10);
            if (!isNaN(fromCard) && fromCard > 0) {
                resolved = fromCard;
            }
        }
        if (!resolved && ts) {
            var tsValue = ts.getValue();
            resolved = extractClientIdFromTomSelectValue(tsValue, ts);
            if (!resolved && select && select.value) {
                resolved = extractClientIdFromTomSelectValue(select.value, ts);
            }
        }

        if (resolved && hidden) {
            hidden.value = String(resolved);
        }
        if (resolved && card) {
            card.dataset.clientId = String(resolved);
        }
        return resolved;
    }

    function readResolvedClientId() {
        return syncResolvedClientIdFromUi();
    }

    function assignPostUrl() {
        var modal = document.getElementById('assignSyncedEmailModal');
        if (modal && modal.getAttribute('data-assign-email-url')) {
            return modal.getAttribute('data-assign-email-url');
        }
        var container = document.getElementById('outlookContainer');
        return container ? container.getAttribute('data-assign-email-url') : '';
    }

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function bindAssignBridge() {
        var btn = document.getElementById('assignEmailConfirmBtn');
        if (!btn || btn.dataset[BRIDGE_FLAG] === '1') {
            return;
        }
        btn.dataset[BRIDGE_FLAG] = '1';

        btn.addEventListener('click', function (event) {
            if (!matterlessAssignMode()) {
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();

            var emailLogInput = document.getElementById('assignEmailLogId');
            var emailLogId = emailLogInput ? parseInt(emailLogInput.value, 10) : 0;
            var clientId = readResolvedClientId();

            if (!emailLogId) {
                if (typeof crmToast === 'function') {
                    crmToast('Select an email first.', 'warning');
                }
                return;
            }
            if (!clientId) {
                if (typeof crmToast === 'function') {
                    crmToast('Please select a client.', 'warning');
                }
                return;
            }

            var assignUrl = assignPostUrl();
            if (!assignUrl) {
                if (typeof crmToast === 'function') {
                    crmToast('Assign action is not available for your account.', 'error');
                }
                return;
            }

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

    function wireModalSync() {
        var modal = document.getElementById('assignSyncedEmailModal');
        if (!modal || modal.dataset.assignBridgeModalV4 === '1') {
            return;
        }
        modal.dataset.assignBridgeModalV4 = '1';
        modal.addEventListener('shown.bs.modal', function () {
            syncResolvedClientIdFromUi();
            bindAssignBridge();
        });
    }

    function boot() {
        wireModalSync();
        bindAssignBridge();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
</script>