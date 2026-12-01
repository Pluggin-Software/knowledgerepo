/*
 * Knowledge Repo
 *
 * This file used to be a copy of the Bluesheets script — item-total arithmetic
 * against an undefined bls_id, for a form this module does not have. Gone.
 *
 * Live search is not here: the search boxes are core's .es_livesearch (3.7.0),
 * which debounces as this file used to and also aborts a superseded request,
 * so the reply to "print" can no longer land after the reply to "printer".
 */

// --- the outside page's landing (3.16.0) -----------------------------------
//
// external-landing.twig, at /shared/guest#t=TOKEN. That page loads this file
// and nothing else (no jQuery), so this part is plain script. The token is in
// the fragment, which the browser never sends: it is read here, the fragment
// is cleared from the address bar and the history entry FIRST, and only then
// is the token posted to guest_signin().
(function () {
    var form = document.getElementById('krepo-guest-signin');
    if (!form) {
        return;
    }

    var hash  = window.location.hash || '';
    var found = /(?:^#|&)t=([A-Za-z0-9_-]{20,128})(?:&|$)/.exec(hash);

    if (hash && window.history && typeof window.history.replaceState === 'function') {
        window.history.replaceState(null, '', window.location.pathname + window.location.search);
    }

    if (!found) {
        document.getElementById('krepo-guest-opening').hidden = true;
        document.getElementById('krepo-guest-missing').hidden = false;
        return;
    }

    form.elements.token.value = found[1];
    form.submit();
})();

// --- an open link's landing (3.17.0) ----------------------------------------
//
// external-link-landing.twig, at /shared/link#k=TOKEN: the same as the
// invitation's. The fragment is cleared from the address bar and the history
// entry FIRST, and only then is the token posted to link_open().
(function () {
    var form = document.getElementById('krepo-link-open');
    if (!form) {
        return;
    }

    var hash  = window.location.hash || '';
    var found = /(?:^#|&)k=([A-Za-z0-9_-]{20,128})(?:&|$)/.exec(hash);

    if (hash && window.history && typeof window.history.replaceState === 'function') {
        window.history.replaceState(null, '', window.location.pathname + window.location.search);
    }

    if (!found) {
        document.getElementById('krepo-link-opening').hidden = true;
        document.getElementById('krepo-link-missing').hidden = false;
        return;
    }

    form.elements.token.value = found[1];
    form.submit();
})();

// --- Copy public link on the outside reader (3.17.0) -------------------------
//
// external-article.twig / external-folder.twig, for a visitor who came by an
// open link. No jQuery there, so plain script, as the staff handler below does
// it: the clipboard where the page may use it, else a scratch field.
(function () {
    var button = document.querySelector('.krepo-outside-copy');
    if (!button) {
        return;
    }

    var label = button.querySelector('.krepo-outside-copy-label');
    var idle  = button.getAttribute('data-label') || 'Copy public link';
    var url   = button.getAttribute('data-url') || '';

    function say(text, ms) {
        label.textContent = text;
        setTimeout(function () { label.textContent = idle; }, ms);
    }

    function fallback() {
        try {
            var field = document.createElement('textarea');
            field.readOnly = true;
            field.value = url;
            field.style.position = 'fixed';
            field.style.opacity = '0';
            button.parentNode.appendChild(field);
            field.select();
            var copied = document.execCommand('copy');
            field.parentNode.removeChild(field);
            say(copied ? 'Link copied' : "Couldn't copy the link", copied ? 1600 : 2400);
        } catch (e) {
            say("Couldn't copy the link", 2400);
        }
    }

    button.addEventListener('click', function () {
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(url).then(function () { say('Link copied', 1600); }).catch(fallback);
        } else {
            fallback();
        }
    });
})();

// everything else is the staff pages', which carry jQuery
if (window.jQuery) jQuery(function ($) {

    // --- the Share dialog (3.15.0) -----------------------------------------
    //
    // share-dialog.twig, in a modal (ajax_share_dialog()). Everything is
    // delegated from document, so it works on whatever the modal loads. Each
    // grant is a .krepo-share-row posting grant[user:12] = viewer|editor; Add
    // makes one, ✕ takes one out (it then posts nothing, which removes the
    // grant). The pickers post nothing themselves. Names are put in with
    // .text(), never as markup.

    function krepo_share_plural(n, one, many) {
        return n + ' ' + (n === 1 ? one : many);
    }

    function krepo_share_list(parts) {
        if (parts.length < 2) {
            return parts.join('');
        }
        return parts.slice(0, -1).join(', ') + ' and ' + parts[parts.length - 1];
    }

    // the warning, the dimmed rows, and Notify with its count
    function krepo_share_refresh(root) {
        var rows     = root.find('.krepo-share-row');
        var everyone = root.find('.krepo-share-access').val() === 'everyone';
        var warning  = root.find('.krepo-share-warning');

        if (warning.length) {
            var people = rows.filter('[data-kind="user"]').length;
            var roles  = rows.length - people;
            var who    = [];

            if (people) { who.push(krepo_share_plural(people, 'person', 'people')); }
            if (roles)  { who.push(krepo_share_plural(roles, 'role', 'roles')); }

            root.find('.krepo-share-warning-who').text('the ' + krepo_share_list(who) + ' added');
            warning.prop('hidden', !(everyone && rows.length));
            //still posted: the server clears them, and switching back keeps them
            root.find('.krepo-share-rows').toggleClass('is-cleared', everyone && rows.length > 0);
        }

        // Notify is about the rows added in THIS dialog, so it shows (ticked)
        // the moment the first one is added, and goes (unticked, so a hidden
        // tick posts nothing) when the last one is taken out again
        // An invitation (3.16.0) is always emailed, since it carries the
        // guest's link, so a pending guest shows the note without the tick
        var added  = rows.filter('[data-new="1"]');
        var guests = root.find('.krepo-share-guest.is-pending').length;
        var notify = root.find('.krepo-share-notify');
        var people = notify.find('.krepo-share-notify-people');
        var box    = notify.find('.krepo-share-notify-box');
        var shown  = added.length > 0 && !everyone;

        if (shown && people.prop('hidden')) {
            box.prop('checked', true);
        }
        if (!shown) {
            box.prop('checked', false);
        }
        people.prop('hidden', !shown);
        notify.prop('hidden', !shown && !guests);

        var counts = root.data('role-counts') || {};
        var named  = added.filter('[data-kind="user"]').length;
        var total  = named;
        var groups = [];

        added.filter('[data-kind="role"]').each(function () {
            var id = String($(this).data('key')).split(':')[1];
            total += parseInt(counts[id], 10) || 0;
            groups.push($(this).find('.krepo-share-name').text());
        });

        var line = '';
        if (added.length) {
            // a person can be added by name and hold a role too, so where
            // there is more than one source the sum is an upper bound
            line = 'Notifies ' + ((groups.length && (named || groups.length > 1)) ? 'up to ' : '')
                 + krepo_share_plural(total, 'person', 'people');
            if (groups.length) {
                line += ' (' + (named ? krepo_share_plural(named, 'person', 'people') + ' added, and ' : '')
                      + 'everyone in ' + krepo_share_list(groups) + '). Only people added by name are emailed.';
            }
        }
        if (guests) {
            line += (line ? ' ' : '') + (guests === 1 ? 'The guest is' : 'Each guest is')
                  + ' emailed an invitation' + (shown ? ', with your note.' : ', with your note if you add one.');
        }
        root.find('.krepo-share-count').text(line);
    }

    // --- outside guests (3.16.0) --------------------------------------------
    //
    // Add turns the invite box into a pending row posting guest_invite[N];
    // ✕ on a saved guest marks it to be withdrawn on save (guest_revoke[]),
    // and pressed again puts it back. The address is put in with .text() and
    // .val(), never as markup.

    $(document).on('click', '.krepo-share .krepo-share-invite-btn', function () {
        var root  = $(this).closest('.krepo-share');
        var box   = root.find('.krepo-share-guest-email');
        var days  = root.find('.krepo-share-guest-days');
        var email = $.trim(String(box.val() || '')).toLowerCase();

        if (!email || (box[0].checkValidity && !box[0].checkValidity())) {
            if (box[0].reportValidity) {
                box[0].reportValidity();
            }
            box.trigger('focus');
            return;
        }

        var found = root.find('.krepo-share-guest').filter(function () {
            return String($(this).attr('data-email') || $(this).find('.krepo-share-name').text()).toLowerCase() === email;
        });

        if (!found.length) {
            var n = (root.data('guest-n') || root.find('.krepo-share-guest.is-pending').length) + 1;
            root.data('guest-n', n);

            found = $('<li class="krepo-share-guest is-pending">')
                .attr('data-email', email)
                .append($('<span class="krepo-share-name">').text(email))
                .append($('<span class="krepo-share-email">').text('Guest · view only · '
                    + days.find('option:selected').text() + ' · invited when you save'))
                .append($('<input type="hidden">').attr('name', 'guest_invite[' + n + '][email]').val(email))
                .append($('<input type="hidden">').attr('name', 'guest_invite[' + n + '][days]').val(days.val()))
                .append($('<button type="button" class="krepo-share-remove">')
                    .attr('aria-label', 'Remove ' + email)
                    .html('&times;'));

            root.find('.krepo-share-rows').append(found);
        }

        found.addClass('is-flash');
        setTimeout(function () { found.removeClass('is-flash'); }, 900);

        box.val('');
        krepo_share_refresh(root);
    });

    // Enter in the invite box adds the address rather than saving the dialog
    $(document).on('keydown', '.krepo-share .krepo-share-guest-email', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            $(this).closest('.krepo-share').find('.krepo-share-invite-btn').trigger('click');
        }
    });

    $(document).on('click', '.krepo-share .krepo-share-guest-revoke', function () {
        var row     = $(this).closest('.krepo-share-guest');
        var marked  = row.hasClass('is-revoked');
        var email   = row.find('.krepo-share-name').text();

        row.toggleClass('is-revoked', !marked);
        row.find('.krepo-share-renew').prop('disabled', !marked);

        if (marked) {
            row.find('input[name="guest_revoke[]"]').remove();
            $(this).html('&times;').attr('aria-label', 'Remove ' + email);
        } else {
            row.append($('<input type="hidden" name="guest_revoke[]">').val(String(row.data('guest-id'))));
            $(this).text('Undo').attr('aria-label', 'Keep ' + email);
        }
    });

    $(document).on('click', '.krepo-share .krepo-share-add-btn', function () {
        var root   = $(this).closest('.krepo-share');
        var kind   = $(this).data('kind') === 'role' ? 'role' : 'user';
        var picker = root.find(kind === 'role' ? '#krepo-share-role' : '#krepo-share-person');
        var id     = parseInt(picker.val(), 10);

        if (!id) {
            return;
        }

        var key  = kind + ':' + id;
        var name = $.trim(picker.find('option:selected').text());

        // one row per person or role: adding it again leaves the one there
        var found = root.find('.krepo-share-row').filter(function () {
            return $(this).attr('data-key') === key;
        });

        if (!found.length) {
            var select = $('<select class="form form-select krepo-share-select">')
                .attr('name', 'grant[' + key + ']')
                .attr('aria-label', 'Access for ' + name)
                .append($('<option value="viewer">').text('Viewer'))
                .append($('<option value="editor">').text('Editor'))
                .val('viewer');

            found = $('<li class="krepo-share-row">')
                .attr('data-key', key)
                .attr('data-kind', kind)
                .attr('data-new', '1')
                .append($('<span class="krepo-share-name">').text(name))
                .append(select)
                .append($('<button type="button" class="krepo-share-remove">')
                    .attr('aria-label', 'Remove ' + name)
                    .html('&times;'));

            root.find('.krepo-share-rows').append(found);
        }

        found.addClass('is-flash');
        setTimeout(function () { found.removeClass('is-flash'); }, 900);

        picker.val('').trigger('change');
        krepo_share_refresh(root);
    });

    $(document).on('click', '.krepo-share .krepo-share-remove', function () {
        var root = $(this).closest('.krepo-share');

        // a grant row, or an invitation not yet saved
        $(this).closest('.krepo-share-row, .krepo-share-guest.is-pending').remove();
        krepo_share_refresh(root);
    });

    $(document).on('change', '.krepo-share .krepo-share-access', function () {
        krepo_share_refresh($(this).closest('.krepo-share'));
    });

    // Copy link: the dialog's own button AND the plain one the article page
    // shows instead of Share for whoever can read an article but not share it
    // (3.15.0). One handler, delegated from document with no ancestor to
    // scope it to, serves both.
    $(document).on('click', '.krepo-copy-link', function () {
        var button = $(this);
        var label  = button.find('.krepo-copy-link-label');
        var url    = String(button.data('url') || '');
        // "Copy link", or "Copy public link" for an open link (3.17.0)
        var idle   = String(button.data('label') || 'Copy link');

        function done() {
            label.text('Link copied');
            setTimeout(function () { label.text(idle); }, 1600);
        }

        // the scratch-field-and-execCommand fallback, for a browser with no
        // navigator.clipboard AND for a denied/failed clipboard-write — a
        // rejected promise must not fail silently (fix round 1)
        function fallback() {
            try {
                var field = $('<textarea readonly>').val(url).css({position: 'fixed', opacity: 0}).appendTo(button.parent());
                field[0].select();
                var copied = document.execCommand('copy');
                field.remove();

                if (copied) {
                    done();
                } else {
                    failed();
                }
            } catch (e) {
                failed();
            }
        }

        function failed() {
            label.text("Couldn't copy — select the address bar");
            setTimeout(function () { label.text(idle); }, 2400);
        }

        // navigator.clipboard needs a secure context; elsewhere, or if it
        // rejects (permission denied, no user gesture, …), the fallback does
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(url).then(done).catch(fallback);
        } else {
            fallback();
        }
    });

    // --- the open link in the Share dialog (3.17.0) ----------------------------
    //
    // The switch shows the link's settings or "Only people with access can
    // open it."; Save does the rest. "Make a new link" asks in the dialog
    // (never a native confirm, which a delegated handler cannot rely on), then
    // marks link_new and saves.

    $(document).on('change', '.krepo-share .krepo-share-link-on', function () {
        var box = $(this).closest('.krepo-share-public');
        var on  = $(this).is(':checked');
        box.find('.krepo-share-public-settings').prop('hidden', !on);
        box.find('.krepo-share-public-off').prop('hidden', on);
        if (!on) {
            box.find('.krepo-share-link-new').val('');
            box.find('.krepo-share-public-confirm').prop('hidden', true);
        }
    });

    $(document).on('click', '.krepo-share .krepo-share-link-renew', function () {
        $(this).closest('.krepo-share-public').find('.krepo-share-public-confirm').prop('hidden', false)
            .find('.krepo-share-link-renew-go').trigger('focus');
    });

    $(document).on('click', '.krepo-share .krepo-share-link-renew-cancel', function () {
        var box = $(this).closest('.krepo-share-public');
        box.find('.krepo-share-public-confirm').prop('hidden', true);
        box.find('.krepo-share-link-new').val('');
    });

    $(document).on('click', '.krepo-share .krepo-share-link-renew-go', function () {
        var box  = $(this).closest('.krepo-share-public');
        var form = box.closest('form');
        box.find('.krepo-share-link-new').val('1');
        if (form[0] && form[0].requestSubmit) {
            form[0].requestSubmit();
        } else {
            form.trigger('submit');
        }
    });

    // --- folders (3.12.0) ----------------------------------------------------
    //
    // Every write goes through PostRouter as an ajax action on this page, the
    // way the rest of the module does; jQuery's requests carry the CSRF token
    // (csrf.js), and each handler checks who is asking for itself.

    var krepo_class = 'estuaries_modules\\KnowledgeRepo\\KnowledgeRepo';

    // the sidebar folds away only on a phone; widening the window shows it again
    var krepo_wide = window.matchMedia('(min-width: 761px)');
    if (krepo_wide.addEventListener) {
        krepo_wide.addEventListener('change', function () {
            if (krepo_wide.matches) { $('.krepo-side').attr('open', ''); }
        });
    }

    function krepo_post(usemethod, data) {
        return $.post(window.location.pathname, $.extend({
            useclass: krepo_class, usemethod: usemethod, action: 'ajax'
        }, data)).then(function (reply) {
            try { return typeof reply === 'string' ? JSON.parse(reply) : reply; }
            catch (e) { return { ok: false, error: 'The server sent something unexpected.' }; }
        }, function () {
            return { ok: false, error: 'That did not reach the server. Try again.' };
        });
    }

    // a short note in the corner, for what a drop did not do
    function krepo_note(text) {
        var note = $('<div class="krepo-note" role="status"></div>').text(text).appendTo('body');
        setTimeout(function () { note.fadeOut(300, function () { note.remove(); }); }, 4200);
    }

    // the tree: ▸ opens a branch, ▾ closes it and everything inside
    function krepo_kids(id) {
        return $('.krepo-tree-row').filter(function () { return String($(this).data('parent')) === String(id); });
    }
    function krepo_close(id) {
        krepo_kids(id).each(function () {
            $(this).prop('hidden', true);
            krepo_close($(this).data('folder'));
        });
    }
    function krepo_open(id) {
        krepo_kids(id).each(function () {
            var row = $(this);
            row.prop('hidden', false);
            if (row.attr('aria-expanded') === 'true') { krepo_open(row.data('folder')); }
        });
    }
    $(document).on('click', '.krepo-tree .krepo-twisty', function (e) {
        e.preventDefault();
        var row  = $(this).closest('.krepo-tree-row');
        var open = row.attr('aria-expanded') !== 'true';
        row.attr('aria-expanded', open ? 'true' : 'false');
        $(this).text(open ? '▾' : '▸').attr('aria-label', (open ? 'Close ' : 'Open ') + row.find('.krepo-cat-name').text());
        if (open) { krepo_open(row.data('folder')); } else { krepo_close(row.data('folder')); }
    });

    // the view switch: remembered for this person, then the folder again
    $(document).on('click', '.krepo-view', function () {
        if ($(this).hasClass('on')) { return; }
        krepo_post('ajax_set_view', { view: $(this).data('view') }).then(function (r) {
            if (r.ok) { window.location.reload(); } else { krepo_note(r.error); }
        });
    });

    // "Move to…", the non-drag way to move a folder
    $(document).on('click', '.krepo-move-go', function () {
        var button = $(this);
        krepo_post('ajax_move_folder', { folder: button.data('folder'), parent: $('#krepo_move_to').val() }).then(function (r) {
            if (r.ok) { window.location.reload(); } else { krepo_note(r.error); }
        });
    });

    // "New folder": inside the folder on screen, or at the top level; the
    // page then opens the new folder
    function krepo_new_folder(button) {
        var box  = button.closest('.krepo-new-folder');
        var name = $.trim(box.find('.krepo-new-name').val());
        if (!name) { box.find('.krepo-new-name').trigger('focus'); return; }
        krepo_post('ajax_new_folder', {
            parent: button.data('parent'), title: name, kind: box.find('.krepo-new-kind').val() || ''
        }).then(function (r) {
            if (r.ok) { window.location.href = r.url; } else { krepo_note(r.error); }
        });
    }
    $(document).on('click', '.krepo-new-go', function () { krepo_new_folder($(this)); });
    $(document).on('keydown', '.krepo-new-name', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); krepo_new_folder($(this).closest('.krepo-new-folder').find('.krepo-new-go')); }
    });
    // toggle does not bubble, so it is caught on the way down instead
    document.addEventListener('toggle', function (e) {
        if (e.target.matches && e.target.matches('.krepo-menu') && e.target.open) {
            $(e.target).find('.krepo-new-name').trigger('focus');
        }
    }, true);

    // what a filing request's answer means, for a drop and for "Move to…"
    function krepo_after_filing(r) {
        if (!r.ok) { krepo_note(r.error); return; }
        if (r.note) {
            krepo_note(r.note);
            setTimeout(function () { window.location.reload(); }, 2600);
            return;
        }
        window.location.reload();
    }

    // "Move to…" for an article (3.12.4): the non-drag way, for phones and
    // keyboards. One popover at a time, built from the page's list of places
    // (<template id="krepo_file_places">). Move leaves this folder, like a
    // drag; "Keep it here too" files it in both, like Option-drag.
    var krepo_pop = null;
    function krepo_close_pop() {
        if (krepo_pop) { krepo_pop.remove(); krepo_pop = null; }
    }
    $(document).on('click', '.krepo-move-article', function (e) {
        e.preventDefault();
        // the closer below is on document too, so it must not see this click
        e.stopImmediatePropagation();
        var places = document.getElementById('krepo_file_places');
        if (!places) { return; }
        krepo_close_pop();

        var button = $(this);
        var from   = $(places).data('from') || 0;
        var pop    = $('<div class="krepo-popover" role="dialog" aria-label="Move to another folder"></div>');
        $('<label for="krepo_pop_to"></label>').text('Move “' + button.data('title') + '” to').appendTo(pop);
        var to = $('<select id="krepo_pop_to" class="form form-control"></select>')
            .append(document.importNode(places.content, true)).appendTo(pop);
        var actions = $('<div class="krepo-popover-actions"></div>').appendTo(pop);
        function file(leave) {
            krepo_post('ajax_file_article', { article: button.data('article'), folder: to.val(), from: leave ? from : 0 })
                .then(krepo_after_filing);
        }
        $('<button type="button" class="btn btn-sm btn-primary">Move</button>').on('click', function () { file(true); }).appendTo(actions);
        $('<button type="button" class="btn btn-sm krepo-btn-quiet">Keep it here too</button>').on('click', function () { file(false); }).appendTo(actions);
        $('<button type="button" class="btn btn-sm btn-link">Cancel</button>').on('click', krepo_close_pop).appendTo(actions);

        pop.appendTo('body');
        // under the button on a wide screen; a phone's CSS makes it a sheet
        var at = this.getBoundingClientRect();
        pop.css({
            top: at.bottom + window.scrollY + 6,
            left: Math.max(8, Math.min(at.right + window.scrollX - pop.outerWidth(), window.innerWidth - pop.outerWidth() - 8))
        });
        krepo_pop = pop;
        to.trigger('focus');
    });
    $(document).on('click', function (e) {
        if (krepo_pop && !$(e.target).closest('.krepo-popover').length) { krepo_close_pop(); }
    });
    $(document).on('keydown', function (e) {
        if (e.key === 'Escape') { krepo_close_pop(); }
    });

    // List: ▸ on a folder row opens it in place, one level deep
    $(document).on('click', '.krepo-open-in-place', function () {
        var button = $(this);
        var row    = button.closest('tr');
        var id     = row.data('folder');
        var open   = button.attr('aria-expanded') !== 'true';

        $('tr[data-in-place-of="' + id + '"]').remove();
        button.attr('aria-expanded', open ? 'true' : 'false').text(open ? '▾' : '▸');
        if (!open) { return; }

        $.post(window.location.pathname, {
            useclass: krepo_class, usemethod: 'ajax_folder_rows', action: 'ajax',
            folder: id, depth: (parseInt(row.data('depth'), 10) || 0) + 1
        }).then(function (html) {
            $(html).filter('tr').attr('data-in-place-of', id).insertAfter(row);
        });
    });

    // drag and drop, Finder-style (3.12.1): an article dragged out of a
    // folder onto another MOVES there — it leaves the folder it came from;
    // holding Option/Alt at the drop copies it instead (filed in both). From
    // anywhere that is not a folder it can only be added. A folder dragged
    // (from the tree) onto a folder moves inside it. The browser's own drag
    // and drop, so nothing to load; phones use "Move to…" and the form.
    var krepo_drag = null;

    $(document).on('dragstart', '[data-article][draggable="true"]', function (e) {
        var item = $(this);
        // the folder it is being dragged OUT of: the one a row was opened in
        // place from, the column it sits in (Columns), else the folder on
        // screen; 0 on All articles and the like
        var from = item.closest('tr[data-in-place-of]').data('in-place-of')
            || item.closest('.krepo-col[data-folder]').data('folder')
            || $('.krepo-folder-bar').data('folder') || 0;
        krepo_drag = { kind: 'article', id: item.data('article'), from: from };
        e.originalEvent.dataTransfer.effectAllowed = 'copyMove';
        e.originalEvent.dataTransfer.setData('text/plain', 'article:' + krepo_drag.id);
    });
    $(document).on('dragstart', '.krepo-tree-row[data-movable]', function (e) {
        krepo_drag = { kind: 'folder', id: $(this).data('folder') };
        e.originalEvent.dataTransfer.effectAllowed = 'move';
        e.originalEvent.dataTransfer.setData('text/plain', 'folder:' + krepo_drag.id);
    });
    $(document).on('dragend', function () {
        krepo_drag = null;
        $('.krepo-drop-over').removeClass('krepo-drop-over');
    });

    // Importing files (3.14.0). Files dropped from the desktop, or picked with
    // "Import files…", go to the folder they were dropped on (or the one on
    // screen), one request each, with a line per file saying how it went.
    function krepo_import_rules() {
        var btn = $('.krepo-import-btn');
        return {
            max: Number(btn.data('max-bytes')) || 0,
            maxFiles: Number(btn.data('max-files')) || 25,
            formats: btn.data('formats') || [],
            refusals: btn.data('refusals') || {}
        };
    }
    function krepo_mb(bytes) {
        return (Math.round(bytes / 104857.6) / 10) + ' MB';
    }
    function krepo_import(files, folder) {
        var rules = krepo_import_rules();
        if (!rules.max) { return; }
        if (files.length > rules.maxFiles) {
            krepo_note('Drop up to ' + rules.maxFiles + ' files at a time.');
            return;
        }

        var panel = $('<div class="krepo-import-panel" role="status" aria-live="polite">'
            + '<h3>Importing</h3><ul></ul>'
            + '<button type="button" class="btn btn-sm btn-primary krepo-import-close" hidden>Done</button></div>').appendTo('body');
        var list = panel.find('ul');
        var queue = [];
        var imported = 0;
        var failed = 0;

        function line(li, ok, text, url) {
            li.removeClass('waiting').addClass(ok ? 'done' : 'failed');
            var mark = $('<span class="krepo-import-mark" aria-hidden="true"></span>').text(ok ? '✓' : '✗');
            var what = url ? $('<a></a>').attr('href', url).text(li.data('name')) : $('<span></span>').text(li.data('name'));
            li.empty().append(mark, ' ', what);
            if (text) { li.append($('<small></small>').text(' · ' + text)); }
        }

        $.each(files, function (i, f) {
            var li = $('<li class="waiting"></li>').data('name', f.name).text(f.name).appendTo(list);
            var ext = f.name.indexOf('.') >= 0 ? f.name.split('.').pop().toLowerCase() : '';
            var why = rules.refusals[ext]
                || (rules.formats.indexOf(ext) < 0
                    ? (ext === '' ? "Can't import files without an extension." : "Can't import ." + ext + ' files.')
                    : '')
                || (f.size > rules.max ? 'Too big (' + krepo_mb(f.size) + '; the limit is ' + krepo_mb(rules.max) + ').' : '');
            if (why) { line(li, false, why); failed++; } else { queue.push({ file: f, li: li }); }
        });

        function finish() {
            panel.find('h3').text(imported ? 'Imported ' + imported + (failed ? ', ' + failed + ' not' : '') : 'Nothing imported');
            var close = panel.find('.krepo-import-close').prop('hidden', false);
            close.on('click', function () {
                if (imported) { window.location.reload(); } else { panel.remove(); }
            });
            if (imported && !failed) { setTimeout(function () { window.location.reload(); }, 1200); }
        }

        (function next() {
            var job = queue.shift();
            if (!job) { finish(); return; }
            var data = new FormData();
            data.append('useclass', krepo_class);
            data.append('usemethod', 'ajax_import_file');
            data.append('action', 'ajax');
            data.append('folder', folder || 0);
            data.append('file', job.file);
            $.ajax({ url: window.location.pathname, type: 'POST', data: data, processData: false, contentType: false })
                .then(function (reply) {
                    try { return typeof reply === 'string' ? JSON.parse(reply) : reply; }
                    catch (e) { return { ok: false, error: 'The server sent something unexpected.' }; }
                }, function () {
                    return { ok: false, error: "That didn't reach the server." };
                })
                .then(function (r) {
                    if (r.ok) { imported++; line(job.li, true, r.note, r.url); }
                    else { failed++; line(job.li, false, r.error); }
                    if (r.signed_out) {
                        $.each(queue, function (i, rest) { line(rest.li, false, 'Not sent: sign in again.'); failed++; });
                        queue = [];
                    }
                    next();
                });
        })();
    }

    // the folder on screen, else none (My Personal Articles)
    function krepo_folder_here() {
        return $('.krepo-folder-bar').data('folder') || 0;
    }

    function krepo_has_files(e) {
        var types = e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.types;
        return !!types && Array.prototype.indexOf.call(types, 'Files') >= 0;
    }

    // Import files… is a real button (reachable by keyboard); it opens the
    // hidden picker that sits beside it
    $(document).on('click', '.krepo-import-btn', function () {
        var input = $(this).siblings('.krepo-import-input')[0];
        if (input) { input.click(); }
    });

    $(document).on('change', '.krepo-import-input', function () {
        var files = this.files;
        if (files && files.length) { krepo_import(files, krepo_folder_here()); }
        this.value = '';
    });

    // a drop anywhere in the list area is an import into the folder on screen
    $(document).on('dragover', '#krepo_results', function (e) {
        if (krepo_drag || !krepo_has_files(e)) { return; }
        e.preventDefault();
        e.originalEvent.dataTransfer.dropEffect = 'copy';
        $(this).addClass('krepo-drop-over');
    });
    $(document).on('dragleave', '#krepo_results', function () {
        $(this).removeClass('krepo-drop-over');
    });
    $(document).on('drop', '#krepo_results', function (e) {
        if (krepo_drag || !krepo_has_files(e)) { return; }
        e.preventDefault();
        $(this).removeClass('krepo-drop-over');
        krepo_import(e.originalEvent.dataTransfer.files, krepo_folder_here());
    });

    // "Imported, to check" (3.14.0): the header tick ticks every row on the page
    $(document).on('change', '.krepo-tick-all', function () {
        $(this).closest('table').find('input[name="ids[]"]').prop('checked', this.checked);
    });

    var krepo_targets = '.krepo-tree-row, .krepo-drop[data-folder]';
    $(document).on('dragover', krepo_targets, function (e) {
        // the innermost target answers: a folder name inside a column, not
        // the column around it as well
        e.stopPropagation();
        $('.krepo-drop-over').not(this).removeClass('krepo-drop-over');
        if (!krepo_drag && krepo_has_files(e)) {
            e.preventDefault();
            e.originalEvent.dataTransfer.dropEffect = 'copy';
            $(this).addClass('krepo-drop-over');
            return;
        }
        if (!krepo_drag || (krepo_drag.kind === 'folder' && String($(this).data('folder')) === String(krepo_drag.id))) { return; }
        e.preventDefault();
        // the cursor says which it will be: a copy with Option/Alt, or with
        // nowhere to move from; otherwise a move
        var copy = krepo_drag.kind === 'article' && (e.originalEvent.altKey || !krepo_drag.from);
        e.originalEvent.dataTransfer.dropEffect = copy ? 'copy' : 'move';
        $(this).addClass('krepo-drop-over');
    });
    $(document).on('dragleave', krepo_targets, function (e) {
        e.stopPropagation();
        $(this).removeClass('krepo-drop-over');
    });
    $(document).on('drop', krepo_targets, function (e) {
        e.preventDefault();
        e.stopPropagation();
        var target = $(this);
        target.removeClass('krepo-drop-over');
        if (!krepo_drag) {
            if (krepo_has_files(e)) { krepo_import(e.originalEvent.dataTransfer.files, target.data('folder')); }
            return;
        }

        var drag = krepo_drag;
        krepo_drag = null;
        var folder = target.data('folder');
        var request = drag.kind === 'article'
            ? krepo_post('ajax_file_article', { article: drag.id, folder: folder, from: e.originalEvent.altKey ? 0 : drag.from })
            : krepo_post('ajax_move_folder', { folder: drag.id, parent: folder });

        request.then(krepo_after_filing);
    });

});
