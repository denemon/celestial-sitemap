/**
 * Celestial Sitemap — Admin JS
 *
 * Handles settings, robots.txt, sitemap flush, redirects, and 404 log AJAX actions
 * with localized messages (celAdmin.i18n), safe payload extraction, notice timer
 * management, and duplicate-submission locking.
 */
(function ($) {
    'use strict';

    var noticeTimer = null;

    function i18n(key, fallback) {
        if (typeof celAdmin !== 'undefined' && celAdmin.i18n && typeof celAdmin.i18n[key] === 'string' && celAdmin.i18n[key] !== '') {
            return celAdmin.i18n[key];
        }
        return fallback;
    }

    /**
     * Show a notice on the current admin page.
     * Looks for the first visible cel notice container.
     */
    function showMessage(text, type) {
        var $notice = $('#cel-settings-notice, #cel-redirect-notice, #cel-404-notice, #cel-robots-notice').first();
        if (!$notice.length) return;
        if (noticeTimer) {
            clearTimeout(noticeTimer);
        }
        $notice
            .removeClass('notice-success notice-error notice-warning hidden')
            .addClass('notice-' + type)
            .empty().append($('<p>').text(text))
            .show();
        noticeTimer = setTimeout(function () { $notice.fadeOut(); }, 4000);
    }

    /**
     * Safely extract an object payload from a WordPress AJAX response.
     */
    function extractPayload(res) {
        if (res && typeof res.data === 'object' && res.data !== null) {
            return res.data;
        }
        return {};
    }

    /**
     * Safely extract a display message from a WordPress AJAX response.
     */
    function extractMessage(res, fallback) {
        var payload = extractPayload(res);
        if (typeof payload.message === 'string' && payload.message !== '') {
            return payload.message;
        }
        if (res && typeof res.data === 'string' && res.data !== '') {
            return res.data;
        }
        return fallback;
    }

    function setBusy($el, busy) {
        if ($el && $el.length && typeof $el.prop === 'function') {
            $el.prop('disabled', !!busy);
        }
    }

    /**
     * Generic AJAX helper.
     */
    function ajax(action, data, cb, $trigger) {
        if (typeof data === 'string') {
            // Serialized form string — append action & nonce
            data += '&action=' + encodeURIComponent(action);
            data += '&_ajax_nonce=' + encodeURIComponent(celAdmin.nonce);
        } else {
            data.action = action;
            data._ajax_nonce = celAdmin.nonce;
        }

        setBusy($trigger, true);

        var req = $.post(celAdmin.ajaxUrl, data, function (res) {
            var payload = extractPayload(res);
            if (res && res.success) {
                showMessage(extractMessage(res, i18n('done', 'Done.')), 'success');
                if (cb) cb(payload);
            } else {
                showMessage(extractMessage(res, i18n('error', 'Error.')), 'error');
            }
        }).fail(function () {
            showMessage(i18n('requestFailed', 'Request failed.'), 'error');
        });

        if (req && typeof req.always === 'function') {
            req.always(function () { setBusy($trigger, false); });
        } else {
            setBusy($trigger, false);
        }
    }

    // ── Save settings ────────────────────────────────────────────────
    $('#cel-settings-form').on('submit', function (e) {
        e.preventDefault();
        // jQuery.serialize() omits unchecked checkboxes.
        // The server-side (AdminController::ajaxSaveSettings) already handles
        // absent checkbox keys as 0, so serialize() is correct here.
        ajax('cel_save_settings', $(this).serialize(), null, $('#cel-save-settings'));
    });

    // ── Save robots.txt ─────────────────────────────────────────────
    $('#cel-robots-txt-form').on('submit', function (e) {
        e.preventDefault();
        var $notice = $('#cel-robots-notice');
        var $btn    = $('#cel-save-robots-txt');
        var data = $(this).serialize();
        data += '&action=cel_save_robots_txt';
        data += '&_ajax_nonce=' + encodeURIComponent(celAdmin.nonce);

        setBusy($btn, true);

        var req = $.post(celAdmin.ajaxUrl, data, function (res) {
            var payload = extractPayload(res);
            if (noticeTimer) {
                clearTimeout(noticeTimer);
            }
            if (res && res.success) {
                var warnings = Array.isArray(payload.warnings) ? payload.warnings : [];
                var lines = [extractMessage(res, i18n('done', 'Done.'))].concat(warnings);
                $notice
                    .removeClass('notice-success notice-error notice-warning hidden')
                    .addClass(warnings.length ? 'notice-warning' : 'notice-success')
                    .empty();
                $.each(lines, function (_, line) {
                    if ($.trim(line)) {
                        $notice.append($('<p>').text(line));
                    }
                });
                $notice.show();
                noticeTimer = setTimeout(function () { $notice.fadeOut(); }, 6000);
            } else {
                $notice
                    .removeClass('notice-success notice-error notice-warning hidden')
                    .addClass('notice-error')
                    .empty().append($('<p>').text(extractMessage(res, i18n('error', 'Error.'))))
                    .show();
            }
        }).fail(function () {
            $notice
                .removeClass('notice-success notice-error notice-warning hidden')
                .addClass('notice-error')
                .empty().append($('<p>').text(i18n('requestFailed', 'Request failed.')))
                .show();
        });

        if (req && typeof req.always === 'function') {
            req.always(function () { setBusy($btn, false); });
        } else {
            setBusy($btn, false);
        }
    });

    // ── Flush sitemap ────────────────────────────────────────────────
    $('#cel-flush-sitemap').on('click', function () {
        ajax('cel_flush_sitemap', {}, null, $(this));
    });

    // ── Add redirect ─────────────────────────────────────────────────
    function submitRedirect() {
        ajax('cel_add_redirect', {
            source: $('#cel-redir-source').val(),
            target: $('#cel-redir-target').val(),
            match_type: $('#cel-redir-match-type').val(),
            status_code: $('#cel-redir-code').val()
        }, function () {
            location.reload();
        }, $('#cel-add-redirect'));
    }

    $('#cel-add-redirect-form').on('submit', function (e) {
        e.preventDefault();
        submitRedirect();
    });

    $('#cel-add-redirect').on('click', function (e) {
        if ($(this).closest('form').length) {
            return;
        }
        e.preventDefault();
        submitRedirect();
    });

    // ── Delete redirect ──────────────────────────────────────────────
    // FIX: data-id is on the parent <tr>, not the button itself.
    $(document).on('click', '.cel-delete-redirect', function () {
        var $btn = $(this);
        var $tr  = $btn.closest('tr');
        var id   = $tr.data('id');
        if (!id || !confirm(i18n('confirmDeleteRedirect', 'Delete this redirect?'))) return;
        ajax('cel_delete_redirect', { id: id }, function () {
            $tr.fadeOut(300, function () { $(this).remove(); });
        }, $btn);
    });

    // ── Delete 404 entry ─────────────────────────────────────────────
    // FIX: data-id is on the parent <tr>, not the button itself.
    $(document).on('click', '.cel-delete-404', function () {
        var $btn = $(this);
        var $tr  = $btn.closest('tr');
        var id   = $tr.data('id');
        if (!id) return;
        ajax('cel_delete_404', { id: id }, function () {
            $tr.fadeOut(300, function () { $(this).remove(); });
        }, $btn);
    });

    // ── Clear 404 log ────────────────────────────────────────────────
    $('#cel-clear-404').on('click', function () {
        if (!confirm(i18n('confirmClear404', 'Clear all 404 entries?'))) return;
        ajax('cel_clear_404', {}, function () {
            location.reload();
        }, $(this));
    });

})(jQuery);
