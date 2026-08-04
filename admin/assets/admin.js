/**
 * FastMigrate admin UI (vanilla JS, no dependencies).
 *
 * @package FastMigrationServerToServer
 */
( function () {
        'use strict';

        var pollTimer = null;
        var redirected = false;
        var pendingLogin = null;   /* login URL held from pre-swap state */
        var authFails = 0;         /* consecutive failed/invalid polls after swap */
        // Seeded from server-rendered state (HOSTWPIO_FM.activeJobRole) so a
        // page refresh mid-rollback can detect a dead session on the first
        // poll. A fresh browser session with no active job gets null here.
        var lastRole = ( window.HOSTWPIO_FM && HOSTWPIO_FM.activeJobRole ) || null;
        var lastActivityBase = null; /* seconds-ago at last poll */
        var lastActivityAt = 0;      /* client timestamp of that poll */
        var activityTimer = null;
        var $ = function ( id ) { return document.getElementById( id ); };

        /* "Last activity Xs ago" — interpolates client-side every second between
           polls so the user always sees a live, moving heartbeat. */
        function renderActivity() {
                var box = $( 'hostwpio-fm-activity' );
                if ( null === lastActivityBase ) {
                        box.style.display = 'none';
                        return;
                }
                var secs = lastActivityBase + Math.floor( ( Date.now() - lastActivityAt ) / 1000 );
                var text;
                if ( secs <= 2 ) {
                        text = HOSTWPIO_FM.i18n.activityNow;
                } else if ( secs < 60 ) {
                        text = HOSTWPIO_FM.i18n.activityAgo.replace( '%s', secs + 's' );
                } else {
                        text = HOSTWPIO_FM.i18n.activityAgo.replace( '%s', Math.floor( secs / 60 ) + 'm ' + ( secs % 60 ) + 's' );
                }
                box.style.display = '';
                $( 'hostwpio-fm-activity-text' ).textContent = text;
                var dot = box.querySelector( '.hostwpio-fm-activity-dot' );
                dot.className = 'hostwpio-fm-activity-dot' + ( secs > 90 ? ' hostwpio-fm-activity-stale' : '' );
        }

        function goToNewSite() {
                if ( redirected || ! pendingLogin ) {
                        return;
                }
                redirected = true;
                $( 'hostwpio-fm-progress-label' ).textContent = HOSTWPIO_FM.i18n.redirecting;

                /* Hard navigate straight to the login screen, pre-addressed back
                   to THIS plugin page (pendingLogin is wp_login_url() with a
                   redirect_to of admin.php?page=<plugin-slug>).
                   A full navigation can't be dismissed like a popup can: it goes
                   straight to a real login form, and logging in there lands back
                   on this exact page automatically. */
                window.location.href = pendingLogin;
        }

        function post( action, data ) {
                var body = new FormData();
                body.append( 'action', action );
                body.append( 'nonce', HOSTWPIO_FM.nonce );
                Object.keys( data || {} ).forEach( function ( k ) {
                        body.append( k, data[ k ] );
                } );
                return fetch( HOSTWPIO_FM.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
                        .then( function ( r ) { return r.json(); } );
        }

        /* Tabs */
        document.querySelectorAll( '.nav-tab' ).forEach( function ( tab ) {
                tab.addEventListener( 'click', function ( e ) {
                        e.preventDefault();
                        document.querySelectorAll( '.nav-tab' ).forEach( function ( t ) { t.classList.remove( 'nav-tab-active' ); } );
                        tab.classList.add( 'nav-tab-active' );
                        $( 'hostwpio-fm-tab-source' ).style.display = 'source' === tab.dataset.tab ? '' : 'none';
                        $( 'hostwpio-fm-tab-dest' ).style.display = 'dest' === tab.dataset.tab ? '' : 'none';
                        var integrityTab = $( 'hostwpio-fm-tab-integrity' );
                        if ( integrityTab ) {
                                integrityTab.style.display = 'integrity' === tab.dataset.tab ? '' : 'none';
                        }
                } );
        } );

        /* Source: prepare migration */
        $( 'hostwpio-fm-generate' ).addEventListener( 'click', function () {
                this.disabled = true;
                post( 'hostwpio_fm_admin_start_backup', {
                        exclusions: $( 'hostwpio-fm-exclusions' ).value,
                        excluded_tables: $( 'hostwpio-fm-excluded-tables' ).value
                } ).then( function ( res ) {
                        $( 'hostwpio-fm-generate' ).disabled = false;
                        if ( ! res.success ) {
                                alert( res.data && res.data.message ? res.data.message : 'Error' );
                                return;
                        }
                        $( 'hostwpio-fm-key-result' ).style.display = '';
                        setCopyEnabled( false );
                        startPolling();
                } );
        } );

        function setCopyEnabled( ready ) {
                var btn = $( 'hostwpio-fm-copy-key' );
                var ta = $( 'hostwpio-fm-key-output' );
                btn.disabled = ! ready;
                ta.classList.toggle( 'hostwpio-fm-key-pending', ! ready );
                btn.textContent = ready ? HOSTWPIO_FM.i18n.copyKey : HOSTWPIO_FM.i18n.preparing;
        }

        /* Copy key */
        $( 'hostwpio-fm-copy-key' ).addEventListener( 'click', function () {
                var ta = $( 'hostwpio-fm-key-output' );
                if ( ! ta.value ) {
                        return;
                }
                ta.select();
                try {
                        navigator.clipboard ? navigator.clipboard.writeText( ta.value ) : document.execCommand( 'copy' );
                        this.textContent = HOSTWPIO_FM.i18n.copied;
                        var btn = this;
                        setTimeout( function () { btn.textContent = HOSTWPIO_FM.i18n.copyKey; }, 1500 );
                } catch ( e ) {}
        } );

        /* Destination: start migration */
        function startMigration( key, skipReachabilityCheck ) {
                var btn = $( 'hostwpio-fm-migrate' );
                btn.disabled = true;
                var payload = { key: key };
                if ( skipReachabilityCheck ) {
                        payload.skip_reachability_check = '1';
                }
                post( 'hostwpio_fm_admin_start_migration', payload )
                        .then( function ( res ) {
                                btn.disabled = false;
                                if ( ! res.success ) {
                                        var message = res.data && res.data.message ? res.data.message : 'Error';
                                        // The pre-flight reachability check is a single test
                                        // request and can occasionally be a false positive.
                                        // Offer to skip straight to the real handshake — only
                                        // for this specific error, after the user has seen
                                        // the warning and explicitly chooses to proceed.
                                        if ( res.data && 'hostwpio_fm_waf' === res.data.code ) {
                                                if ( confirm( message + '\n\n' + HOSTWPIO_FM.i18n.wafTryAnyway ) ) {
                                                        startMigration( key, true );
                                                }
                                                return;
                                        }
                                        alert( message );
                                        return;
                                }
                                lastRole = 'dest';
                                startPolling();
                        } );
        }

        $( 'hostwpio-fm-migrate' ).addEventListener( 'click', function () {
                var key = $( 'hostwpio-fm-key-input' ).value.trim();
                if ( ! key ) {
                        alert( HOSTWPIO_FM.i18n.pasteFirst );
                        return;
                }
                if ( ! confirm( HOSTWPIO_FM.i18n.confirmMigrate ) ) {
                        return;
                }
                startMigration( key, false );
        } );

        /* Job actions */
        function jobAction( action, confirmMsg, btn, busyLabel ) {
                if ( confirmMsg && ! confirm( confirmMsg ) ) {
                        return;
                }
                // Immediate visual feedback on click — confirm's actual deletion
                // work runs across background ticks, so the button only updates
                // once the next poll notices the job's rollback flag flipped off.
                var originalLabel = null;
                if ( btn && busyLabel ) {
                        originalLabel = btn.textContent;
                        btn.disabled = true;
                        btn.textContent = busyLabel;
                }
                post( 'hostwpio_fm_admin_job_action', { job_action: action } ).then( function ( res ) {
                        if ( ! res.success ) {
                                if ( btn && null !== originalLabel ) {
                                        btn.disabled = false;
                                        btn.textContent = originalLabel;
                                }
                                alert( res.data && res.data.message ? res.data.message : 'Error' );
                                return;
                        }
                        if ( res.data && res.data.reset ) {
                                window.location.reload(); /* Abort wiped everything — fresh start. */
                        }
                        // Otherwise: leave the button disabled/busy — the next
                        // poll's render() will hide it once job.rollback flips to
                        // false (purge finished).
                } );
        }
        $( 'hostwpio-fm-btn-confirm' ).addEventListener( 'click', function () {
                jobAction( 'confirm', HOSTWPIO_FM.i18n.confirmPurge, this, HOSTWPIO_FM.i18n.purging );
        } );
        $( 'hostwpio-fm-btn-abort' ).addEventListener( 'click', function () { jobAction( 'abort', HOSTWPIO_FM.i18n.confirmAbort ); } );

        /* Rollback runs synchronously on the server (see ajax_job_action())
           because restoring the ORIGINAL wp_users/wp_usermeta table kills
           THIS browser's session the instant it happens. Hand off to the
           same re-auth flow ("goToNewSite") the migration swap step uses. */
        var rollbackBtn = $( 'hostwpio-fm-btn-rollback' );
        if ( rollbackBtn ) {
                rollbackBtn.addEventListener( 'click', function () {
                        if ( ! confirm( HOSTWPIO_FM.i18n.confirmRollback ) ) {
                                return;
                        }
                        rollbackBtn.disabled = true;
                        rollbackBtn.textContent = HOSTWPIO_FM.i18n.rollingBack;
                        $( 'hostwpio-fm-progress-label' ).textContent = HOSTWPIO_FM.i18n.rollingBack;
                        // The server call below IS the restore — by the time it
                        // resolves, rollback has either finished or is still working
                        // on an unusually slow host. Either way, arm the same re-auth
                        // handoff pendingLogin/goToNewSite() already use.
                        pendingLogin = pendingLogin || HOSTWPIO_FM.loginUrl;
                        post( 'hostwpio_fm_admin_job_action', { job_action: 'rollback' } ).then( function ( res ) {
                                if ( ! res.success ) {
                                        rollbackBtn.disabled = false;
                                        rollbackBtn.textContent = HOSTWPIO_FM.i18n.rollback;
                                        alert( res.data && res.data.message ? res.data.message : 'Error' );
                                        return;
                                }
                                if ( res.data && res.data.stillWorking ) {
                                        // Unusually slow host: still mid-restore. The
                                        // watchdog/next poll will keep advancing it.
                                        rollbackBtn.style.display = 'none';
                                        startPolling();
                                        return;
                                }
                                // Session is very likely already dead (the request
                                // above just replaced the user table) — go straight
                                // to the re-auth flow.
                                goToNewSite();
                        } ).catch( function () {
                                // A network error here is EXPECTED: the table swap can
                                // kill the session/cookie validity mid-response. Treat
                                // it the same as success.
                                goToNewSite();
                        } );
                } );
        }
        $( 'hostwpio-fm-btn-cancel-prep' ).addEventListener( 'click', function () {
                if ( ! confirm( HOSTWPIO_FM.i18n.confirmCancelPrep ) ) {
                        return;
                }
                this.disabled = true;
                this.textContent = HOSTWPIO_FM.i18n.deleting;
                post( 'hostwpio_fm_admin_cancel_prep', {} ).then( function ( res ) {
                        if ( ! res.success ) {
                                alert( res.data && res.data.message ? res.data.message : 'Error' );
                                window.location.reload();
                                return;
                        }
                        window.location.reload(); /* Cancel wiped everything — fresh start. */
                } );
        } );
        $( 'hostwpio-fm-btn-revoke' ).addEventListener( 'click', function () {
                if ( ! confirm( HOSTWPIO_FM.i18n.confirmRevoke ) ) {
                        return;
                }
                post( 'hostwpio_fm_admin_revoke', {} ).then( function () { window.location.reload(); } );
        } );
        $( 'hostwpio-fm-btn-reset' ).addEventListener( 'click', function () {
                /* True factory reset: clear job dirs, temp tables, keys, lock. */
                post( 'hostwpio_fm_admin_reset', {} ).then( function () { window.location.reload(); } );
        } );

        /* Polling */
        var pollInFlight = false;
        function startPolling() {
                if ( pollTimer ) {
                        return;
                }
                poll();
                pollTimer = setInterval( poll, 3000 );
        }

        function humanBytes( b ) {
                if ( b > 1073741824 ) {
                        return ( b / 1073741824 ).toFixed( 1 ) + ' GB';
                }
                if ( b > 1048576 ) {
                        return ( b / 1048576 ).toFixed( 0 ) + ' MB';
                }
                return Math.round( b / 1024 ) + ' KB';
        }

        function humanRate( bps ) {
                if ( bps > 1048576 ) {
                        return ( bps / 1048576 ).toFixed( 1 ) + ' MB/s';
                }
                if ( bps > 1024 ) {
                        return ( bps / 1024 ).toFixed( 0 ) + ' KB/s';
                }
                return Math.round( bps ) + ' B/s';
        }

        function poll() {
                if ( redirected || pollInFlight ) {
                        return; /* Probe loop owns the page now, or previous poll still in flight. */
                }
                pollInFlight = true;
                post( 'hostwpio_fm_admin_status', {} ).then( function ( res ) {
                        pollInFlight = false;
                        if ( ! res.success || ! res.data || ! res.data.job ) {
                                /* After the DB swap this tab's session is dead: polls fail
                                   auth. If a destination job was running, that failure IS the
                                   completion signal. loginUrl is baked at page load, so this
                                   works even when the entire swap fits between two polls. */
                                if ( 'dest' === lastRole && ++authFails >= 2 ) {
                                        pendingLogin = pendingLogin || HOSTWPIO_FM.loginUrl;
                                        goToNewSite();
                                }
                                return;
                        }
                        authFails = 0;
                        lastRole = res.data.job.role || lastRole;
                        render( res.data.job );
                } ).catch( function () {
                        pollInFlight = false;
                        if ( 'dest' === lastRole && ++authFails >= 2 ) {
                                pendingLogin = pendingLogin || HOSTWPIO_FM.loginUrl;
                                goToNewSite();
                        }
                } );
        }

        /* Hosting Environment card renderer — shared by the active-job view
         * (render(), below) AND the proactive page-load probe further down,
         * so restrictive-host warnings show up the moment the page loads. */
        var tiers = {
                turbo: { label: 'TURBO', cls: 'hostwpio-fm-tier-turbo', icon: '⚡' },
                fast: { label: 'FAST', cls: 'hostwpio-fm-tier-fast', icon: '🚀' },
                compat: { label: 'COMPATIBILITY', cls: 'hostwpio-fm-tier-compat', icon: '🛡' }
        };
        function renderHostProfile( local, remote, localTitle, remoteTitle ) {
                if ( ! local && ! remote ) {
                        return;
                }
                var hp = $( 'hostwpio-fm-host-profile' );
                hp.style.display = '';
                var body = $( 'hostwpio-fm-host-profile-body' );
                body.innerHTML = '';
                var addProfile = function ( title, profile ) {
                        if ( ! profile ) { return; }
                        var tier = tiers[ profile.tier ] || { label: profile.tier, cls: '', icon: '' };
                        var head = document.createElement( 'div' );
                        head.className = 'hostwpio-fm-env-head';
                        // Built with real DOM text nodes (not innerHTML string concatenation)
                        // so nothing here can ever be interpreted as markup.
                        var titleSpan = document.createElement( 'span' );
                        titleSpan.textContent = title;
                        var badgeSpan = document.createElement( 'span' );
                        badgeSpan.className = 'hostwpio-fm-tier-badge ' + tier.cls;
                        badgeSpan.textContent = tier.icon + ' ' + tier.label;
                        head.appendChild( titleSpan );
                        head.appendChild( badgeSpan );
                        body.appendChild( head );
                        var ul = document.createElement( 'ul' );
                        ul.className = 'hostwpio-fm-env-list';
                        ( profile.lines || [] ).forEach( function ( line ) {
                                var li = document.createElement( 'li' );
                                var icon = 'yes-alt', cls = 'ok';
                                if ( 0 === line.indexOf( '⚠' ) ) {
                                        icon = 'warning'; cls = 'warn';
                                } else if ( 0 === line.indexOf( '·' ) ) {
                                        icon = 'marker'; cls = 'std';
                                }
                                li.className = 'hostwpio-fm-env-' + cls;
                                // Real DOM nodes, not innerHTML: the line text (which travels
                                // inside the source's manifest for the remote host profile)
                                // goes in via textContent so it can never be interpreted as
                                // markup, regardless of what characters it contains.
                                var iconSpan = document.createElement( 'span' );
                                iconSpan.className = 'dashicons dashicons-' + icon;
                                li.appendChild( iconSpan );
                                li.appendChild( document.createTextNode( line.replace( /^[✓·⚠]\s*/, '' ) ) );
                                ul.appendChild( li );
                        } );
                        body.appendChild( ul );
                };
                addProfile( localTitle, local );
                addProfile( remoteTitle, remote );
        }

        function render( job ) {
                /* Hold the pre-issued login URL for the one-time post-swap redirect.
                   The ONLY trigger is the poll-failure path (session died with the
                   user-table swap). A successful poll means the user is already
                   authenticated. */
                if ( 'dest' === job.role && job.login_redirect ) {
                        pendingLogin = job.login_redirect;
                }

                var panel = $( 'hostwpio-fm-job-panel' );
                panel.style.display = '';
                $( 'hostwpio-fm-tabs' ).style.display = ( 'done' === job.phase || 'failed' === job.phase || 'rollback_done' === job.phase ) ? '' : 'none';

                // .htaccess status — shown right under the intro tagline, calm
                // or urgent. Structured field (not string-matched from warnings).
                var htaccessBox = $( 'hostwpio-fm-htaccess-status' );
                if ( htaccessBox ) {
                        var htaccessText = $( 'hostwpio-fm-htaccess-status-text' );
                        var htaccessIcon = htaccessBox.querySelector( '.dashicons' );
                        // Per design: both states share the same light-orange
                        // "heads up" look rather than WordPress core's notice-info/
                        // notice-error blue/red — told apart by icon + bold weight
                        // only, not by background color.
                        if ( 'included' === job.htaccess_status ) {
                                htaccessBox.className = 'hostwpio-fm-htaccess-status hostwpio-fm-htaccess-status-danger';
                                htaccessIcon.className = 'dashicons dashicons-warning';
                                htaccessText.textContent = HOSTWPIO_FM.i18n.htaccessIncluded;
                                htaccessBox.style.display = '';
                        } else if ( 'excluded' === job.htaccess_status ) {
                                htaccessBox.className = 'hostwpio-fm-htaccess-status hostwpio-fm-htaccess-status-calm';
                                htaccessIcon.className = 'dashicons dashicons-info';
                                htaccessText.textContent = HOSTWPIO_FM.i18n.htaccessExcluded;
                                htaccessBox.style.display = '';
                        } else {
                                htaccessBox.style.display = 'none';
                        }
                }

                var titles = {
                        source: HOSTWPIO_FM.i18n.titleSource + ' — ' + job.phase.replace( /_/g, ' ' ),
                        dest: HOSTWPIO_FM.i18n.titleDest + ' — ' + job.phase.replace( /_/g, ' ' )
                };
                $( 'hostwpio-fm-job-title' ).textContent = titles[ job.role ] || job.phase;

                var bar = $( 'hostwpio-fm-progress-bar' );
                var pctEl = $( 'hostwpio-fm-progress-pct' );
                var pct = ( job.progress && 'number' === typeof job.progress.percent ) ? job.progress.percent : null;

                // Rollback runs the SAME bar backwards (100% → 0% as each real
                // restore step completes) — a distinct amber tone makes that
                // reverse motion unmistakable at a glance. Only while 'rollback'
                // is actually in progress: once finished ('rollback_done'), the
                // bar gets the calm, full, green "done" treatment below.
                bar.classList.toggle( 'hostwpio-fm-rollback', 'rollback' === job.phase );
                bar.classList.toggle( 'hostwpio-fm-rollback-done', 'rollback_done' === job.phase );

                if ( 'rollback_done' === job.phase ) {
                        bar.classList.remove( 'hostwpio-fm-indeterminate' );
                        bar.style.width = '100%';
                        pctEl.textContent = '';
                } else if ( null !== pct ) {
                        bar.classList.remove( 'hostwpio-fm-indeterminate' );
                        bar.style.width = Math.max( 2, Math.min( 100, pct ) ) + '%';
                        pctEl.textContent = pct + '%';
                } else if ( 'failed' === job.phase ) {
                        bar.classList.remove( 'hostwpio-fm-indeterminate' );
                        pctEl.textContent = '';
                } else {
                        bar.classList.add( 'hostwpio-fm-indeterminate' );
                        pctEl.textContent = '';
                }

                $( 'hostwpio-fm-progress-label' ).textContent = job.progress.label || job.phase;

                var terminal = [ 'done', 'failed', 'rollback_done', 'ready', 'awaiting_confirm', 'needs_attention' ].indexOf( job.phase ) > -1;
                if ( ! terminal && 'number' === typeof job.last_activity && job.last_activity > 20 ) {
                        $( 'hostwpio-fm-progress-label' ).textContent = HOSTWPIO_FM.i18n.stallWarning;
                        bar.classList.add( 'hostwpio-fm-stalled' );
                } else {
                        bar.classList.remove( 'hostwpio-fm-stalled' );
                }

                /* 🏆 Trophy banner — the winning moment. */
                var trophyBox = $( 'hostwpio-fm-trophy' );
                if ( job.trophy && [ 'ready', 'finalize', 'awaiting_confirm', 'needs_attention', 'purge', 'done' ].indexOf( job.phase ) > -1 ) {
                        trophyBox.style.display = '';
                        var tpl = job.trophy.rate ? HOSTWPIO_FM.i18n.trophyDest : HOSTWPIO_FM.i18n.trophySource;
                        $( 'hostwpio-fm-trophy-text' ).textContent = tpl
                                .replace( '%1$s', job.trophy.size )
                                .replace( '%2$s', job.trophy.time )
                                .replace( '%3$s', job.trophy.rate || '' );
                } else {
                        trophyBox.style.display = 'none';
                }

                /* Live heartbeat */
                if ( ! terminal && 'number' === typeof job.last_activity ) {
                        lastActivityBase = job.last_activity;
                        lastActivityAt = Date.now();
                        if ( ! activityTimer ) {
                                activityTimer = setInterval( renderActivity, 1000 );
                        }
                        renderActivity();
                } else {
                        lastActivityBase = null;
                        renderActivity();
                }

                /* Transfer speed readout (pull phase only); live_rate is the freshest
                   mid-download sample, progress.rate the tick-level fallback. */
                var speedBox = $( 'hostwpio-fm-speed' );
                var rate = ( null !== job.live_rate && job.live_rate > 0 ) ? job.live_rate
                        : ( job.progress && job.progress.rate ? job.progress.rate : 0 );
                if ( 'pull' === job.phase && rate > 0 ) {
                        speedBox.style.display = '';
                        $( 'hostwpio-fm-speed-rate' ).textContent = humanRate( rate );

                        /* Live strip: % done, remaining, ETA — recomputed every poll. */
                        var t = job.progress.bytes_total, d = job.progress.bytes_done;
                        if ( t > 0 ) {
                                var remaining = Math.max( 0, t - d );
                                var etaS = rate > 1024 ? Math.round( remaining / rate ) : 0;
                                var eta = etaS > 0 ? ( etaS >= 90 ? '~' + Math.round( etaS / 60 ) + ' min left' : '~' + etaS + 's left' ) : '';
                                $( 'hostwpio-fm-live-strip' ).textContent =
                                        Math.round( 100 * d / t ) + '% done · ' + humanBytes( remaining ) + ' remaining' + ( eta ? ' · ' + eta : '' );
                        }
                } else {
                        speedBox.style.display = 'none';
                }

                var errs = $( 'hostwpio-fm-job-errors' );
                errs.innerHTML = '';
                ( job.errors || [] ).forEach( function ( e ) {
                        var p = document.createElement( 'p' );
                        p.textContent = e;
                        errs.appendChild( p );
                } );

                var warns = $( 'hostwpio-fm-job-warnings' );
                warns.innerHTML = '';
                var stickyText = null; // Most recent "IMPORTANT" warning, if any.
                ( job.warnings || [] ).forEach( function ( w ) {
                        // "⚠ IMPORTANT:"-prefixed warnings are genuinely urgent —
                        // they get the dedicated sticky top-of-page banner below
                        // instead of also appearing here.
                        var important = 0 === w.indexOf( '⚠ IMPORTANT:' );
                        if ( important ) {
                                stickyText = w; // Keep the LAST one if several ever fire.
                                return;
                        }
                        var p = document.createElement( 'p' );
                        // Some warning strings already start with their own "⚠ " —
                        // strip any leading one before adding ours so this list
                        // never shows a doubled-up "⚠ ⚠" icon.
                        p.textContent = '⚠ ' + w.replace( /^⚠\s*/, '' );
                        warns.appendChild( p );
                } );

                // The "⚠ IMPORTANT" warning gets a sticky banner placed right
                // under the intro tagline so it can't be scrolled past and
                // persists for the rest of the job. It's the ONLY place this
                // specific warning shows — see the skip above.
                var sticky = $( 'hostwpio-fm-sticky-alert' );
                if ( sticky ) {
                        if ( stickyText ) {
                                $( 'hostwpio-fm-sticky-alert-text' ).textContent = stickyText.replace( /^⚠ IMPORTANT:\s*/, '' );
                                sticky.style.display = '';
                        } else {
                                sticky.style.display = 'none';
                        }
                }

                /* Hosting Environment card (speed tier honesty) */
                if ( job.host_profile && ( job.host_profile.local || job.host_profile.remote ) ) {
                        renderHostProfile(
                                job.host_profile.local,
                                job.host_profile.remote,
                                'dest' === job.role ? 'This server' : 'This server (source)',
                                'Source server'
                        );
                }

                var logEl = $( 'hostwpio-fm-log' );
                var atBottom = logEl.scrollHeight - logEl.scrollTop - logEl.clientHeight < 30;
                logEl.textContent = ( job.log || [] ).join( '\n' );
                if ( atBottom ) {
                        logEl.scrollTop = logEl.scrollHeight;
                }

                /* Full-log download link — the log file on disk is deleted
                   along with the job directory once it finishes/is purged, so
                   this remains the way to keep/share a copy after the fact.
                   Shown whenever there's any log at all, tied to THIS job. */
                var downloadLogLink = $( 'hostwpio-fm-download-log' );
                if ( downloadLogLink ) {
                        if ( job.log && job.log.length ) {
                                downloadLogLink.href = HOSTWPIO_FM.ajaxUrl + '?action=hostwpio_fm_admin_download_log&nonce=' + encodeURIComponent( HOSTWPIO_FM.nonce );
                                downloadLogLink.style.display = '';
                        } else {
                                downloadLogLink.style.display = 'none';
                        }
                }

                /* Source: the key is available once backup reaches ready phase. */
                if ( 'source' === job.role ) {
                        var prepPhases = [ 'enumerate', 'dump_db', 'zip', 'hash', 'manifest' ];
                        if ( prepPhases.indexOf( job.phase ) > -1 || 'ready' === job.phase ) {
                                $( 'hostwpio-fm-key-result' ).style.display = '';
                        }
                        if ( job.key ) {
                                $( 'hostwpio-fm-key-output' ).value = job.key;
                                setCopyEnabled( true );
                        }
                        $( 'hostwpio-fm-btn-cancel-prep' ).style.display = prepPhases.indexOf( job.phase ) > -1 ? '' : 'none';
                }


                /* Buttons by phase */
                $( 'hostwpio-fm-btn-confirm' ).style.display = 'awaiting_confirm' === job.phase ? '' : 'none';
                // Show rollback for both awaiting_confirm and needs_attention phases.
                $( 'hostwpio-fm-btn-rollback' ).style.display = ( job.rollback || 'needs_attention' === job.phase ) ? '' : 'none';
                $( 'hostwpio-fm-btn-abort' ).style.display =
                        ( 'dest' === job.role && [ 'handshake', 'waiting_source', 'pull', 'import_db', 'replace', 'extract', 'rewrite_assets' ].indexOf( job.phase ) > -1 ) ? '' : 'none';
                $( 'hostwpio-fm-btn-revoke' ).style.display = ( 'source' === job.role && 'ready' === job.phase ) ? '' : 'none';
                // "Start over" clears the job registry so the admin gets a
                // fresh, blank screen again. Needed for 'done'/'failed' (still
                // have leftovers to clear) AND for 'rollback_done'/'rollback' —
                // a completed rollback already auto-cleans its OWN disk data,
                // but the job record itself stays around so the summary keeps
                // showing on refresh.
                $( 'hostwpio-fm-btn-reset' ).style.display = ( [ 'done', 'failed', 'rollback', 'rollback_done', 'needs_attention' ].indexOf( job.phase ) > -1 ) ? '' : 'none';

                /* Diagnosis panel: shown when site is broken after migration */
                var diagPanel = $( 'hostwpio-fm-diagnosis' );
                if ( diagPanel ) {
                        if ( 'needs_attention' === job.phase && job.diagnosis ) {
                                diagPanel.style.display = '';
                                // Populate cause.
                                var causeText = $( 'hostwpio-fm-diagnosis-cause-text' );
                                if ( causeText ) {
                                        causeText.textContent = 'php_version' === job.diagnosis.likely_cause
                                                ? HOSTWPIO_FM.i18n.diagCausePhp
                                                : HOSTWPIO_FM.i18n.diagCausePlugin;
                                }
                                // Show PHP version table if mismatch.
                                var phpBox = $( 'hostwpio-fm-diagnosis-php' );
                                if ( phpBox ) {
                                        phpBox.style.display = job.diagnosis.php_mismatch ? '' : 'none';
                                        var srcPhp = $( 'hostwpio-fm-diagnosis-src-php' );
                                        var dstPhp = $( 'hostwpio-fm-diagnosis-dst-php' );
                                        if ( srcPhp ) srcPhp.textContent = job.diagnosis.src_php || '?';
                                        if ( dstPhp ) dstPhp.textContent = job.diagnosis.dst_php || '?';
                                }
                                // Populate fix steps.
                                var stepsEl = $( 'hostwpio-fm-diagnosis-steps' );
                                if ( stepsEl ) {
                                        stepsEl.innerHTML = '';
                                        var steps = job.diagnosis.php_mismatch
                                                ? HOSTWPIO_FM.i18n.diagStepsPhp
                                                : HOSTWPIO_FM.i18n.diagStepsPlugin;
                                        if ( Array.isArray( steps ) ) {
                                                steps.forEach( function ( step ) {
                                                        var li = document.createElement( 'li' );
                                                        li.innerHTML = step; // Allow basic HTML for bold/strong
                                                        stepsEl.appendChild( li );
                                                } );
                                        }
                                }
                                // Set diagnosis page link.
                                var diagLink = $( 'hostwpio-fm-diagnosis-link' );
                                if ( diagLink && job.diagnosis_url ) {
                                        diagLink.href = job.diagnosis_url;
                                        diagLink.style.display = '';
                                } else if ( diagLink ) {
                                        diagLink.style.display = 'none';
                                }
                        } else {
                                diagPanel.style.display = 'none';
                        }
                }
        }

        /* Dynamic disk estimate on the source tab.
         *
         * Re-fetches whenever the exclusions box actually changes (debounced),
         * not just once at page load. The server fingerprints the exclusions
         * text a cached estimate was computed for and treats a changed
         * fingerprint as a cache miss (see ajax_disk_estimate()). */
        ( function () {
                var text = $( 'hostwpio-fm-disk-text' );
                if ( ! text ) {
                        return;
                }
                var exclusionsBox = $( 'hostwpio-fm-exclusions' );
                var debounceTimer = null;

                function fetchEstimate() {
                        post( 'hostwpio_fm_admin_disk_estimate', {
                                exclusions: exclusionsBox ? exclusionsBox.value : ''
                        } ).then( function ( res ) {
                                if ( ! res.success ) {
                                        text.textContent = HOSTWPIO_FM.i18n.diskUnknown;
                                        return;
                                }
                                var d = res.data;
                                var size = d.site_size + ( d.partial ? '+' : '' );
                                var msg;
                                if ( 'ok' === d.verdict ) {
                                        msg = HOSTWPIO_FM.i18n.diskOk;
                                } else if ( 'tight' === d.verdict ) {
                                        msg = HOSTWPIO_FM.i18n.diskTight;
                                } else if ( 'low' === d.verdict ) {
                                        msg = HOSTWPIO_FM.i18n.diskLow;
                                } else {
                                        msg = HOSTWPIO_FM.i18n.diskUnknownFree;
                                }
                                text.textContent = msg.replace( '%1$s', size ).replace( '%2$s', d.free_space || '?' );
                                var notice = $( 'hostwpio-fm-disk-notice' );
                                if ( 'low' === d.verdict ) {
                                        notice.className = 'notice notice-error inline';
                                } else if ( 'tight' === d.verdict ) {
                                        notice.className = 'notice notice-warning inline';
                                } else {
                                        // Reset back to the calm/info style — without this, a
                                        // notice once escalated to warning/error stayed that
                                        // color even after excluding enough to become safe again.
                                        notice.className = 'notice notice-info inline';
                                }
                        } ).catch( function () {
                                text.textContent = HOSTWPIO_FM.i18n.diskUnknown;
                        } );
                }

                fetchEstimate();

                if ( exclusionsBox ) {
                        exclusionsBox.addEventListener( 'input', function () {
                                text.textContent = HOSTWPIO_FM.i18n.diskRechecking || HOSTWPIO_FM.i18n.diskUnknown;
                                window.clearTimeout( debounceTimer );
                                debounceTimer = window.setTimeout( fetchEstimate, 800 );
                        } );
                }
        } )();

        /* Proactive Hosting Environment probe — shows this server's speed
         * tier and any restrictive-host warnings the moment the page loads.
         * Skipped entirely if a job is already running/finished (render()
         * will populate the card with that job's own richer profile instead). */
        ( function () {
                if ( ! $( 'hostwpio-fm-host-profile' ) ) {
                        return;
                }
                post( 'hostwpio_fm_admin_host_profile', {} ).then( function ( res ) {
                        if ( ! res.success || ! res.data || ! res.data.local ) {
                                return;
                        }
                        // Don't clobber a richer job-driven profile if one already
                        // rendered first (e.g. a fast poll response beat this call).
                        if ( $( 'hostwpio-fm-host-profile' ).style.display === '' ) {
                                return;
                        }
                        renderHostProfile( res.data.local, null, 'This server', '' );
                } ).catch( function () {} );
        } )();

        /* Root/wp-content folder browser (inside "Advanced: exclusions") — a
         * see-what's-there view of the real WordPress install, one level at
         * a time, backed by the SAME exclusions textarea the prepare step
         * already reads. Unchecking an item just adds its exclude-path as a
         * line in that textarea. Folders expand lazily (one AJAX call per
         * folder opened).
         *
         * Plugins/themes show as single, non-expandable toggle rows — never
         * drillable — since selectively excluding files INSIDE an active
         * plugin can silently break it. */
        ( function () {
                var container  = $( 'hostwpio-fm-root-items' );
                var exclusions = $( 'hostwpio-fm-exclusions' );
                var details    = container ? container.closest( 'details' ) : null;
                if ( ! container || ! exclusions || ! details ) {
                        return;
                }
                var rootLoaded = false;
                // Cache of exclude_path -> checkbox element, so a textarea edit
                // can re-sync every currently-rendered row regardless of depth.
                var checkboxByExcludePath = {};

                function exclusionLines() {
                        return exclusions.value.split( '\n' ).map( function ( l ) { return l.trim(); } ).filter( function ( l ) { return '' !== l; } );
                }

                function isExcludedByPath( excludePath ) {
                        return exclusionLines().indexOf( excludePath ) > -1;
                }

                function isExcludedByAncestor( excludePath ) {
                        return exclusionLines().some( function ( line ) {
                                if ( ! line ) {
                                        return false;
                                }
                                return line === excludePath || 0 === ( excludePath + '/' ).indexOf( line + '/' );
                        } );
                }

                function setExcluded( excludePath, excluded ) {
                        var lines = exclusionLines();
                        var idx = lines.indexOf( excludePath );
                        if ( excluded && -1 === idx ) {
                                lines.push( excludePath );
                        } else if ( ! excluded && idx > -1 ) {
                                lines.splice( idx, 1 );
                        }
                        exclusions.value = lines.join( '\n' );
                }

                function badgeFor( item ) {
                        if ( item.blocked ) {
                                var badge = document.createElement( 'span' );
                                badge.className = 'hostwpio-fm-integrity-chip hostwpio-fm-integrity-chip-neutral';
                                badge.textContent = HOSTWPIO_FM.i18n.rootItemNeverMigrated;
                                badge.title = HOSTWPIO_FM.i18n.rootItemNeverMigratedWhy;
                                return badge;
                        }
                        if ( item.noise ) {
                                var noiseBadge = document.createElement( 'span' );
                                noiseBadge.className = 'hostwpio-fm-integrity-chip hostwpio-fm-integrity-chip-unknown';
                                noiseBadge.textContent = HOSTWPIO_FM.i18n.rootItemSkippedByDefault;
                                return noiseBadge;
                        }
                        return null;
                }

                // Builds one row + (if expandable) an empty child-list placeholder
                // that gets filled in on first expand. Returns the row's wrapper.
                function buildRow( item, depth ) {
                        var wrap = document.createElement( 'div' );
                        wrap.className = 'hostwpio-fm-root-node';

                        var uneditable = item.blocked || item.noise;
                        var row = document.createElement( 'div' );
                        row.className = 'hostwpio-fm-root-item' + ( uneditable ? ' hostwpio-fm-root-item-blocked' : '' );
                        row.style.paddingLeft = ( 10 + depth * 18 ) + 'px';

                        var toggle = document.createElement( 'span' );
                        toggle.className = 'hostwpio-fm-root-toggle';
                        if ( item.expandable ) {
                                toggle.classList.add( 'dashicons', 'dashicons-arrow-right-alt2' );
                                toggle.setAttribute( 'role', 'button' );
                                toggle.setAttribute( 'aria-label', HOSTWPIO_FM.i18n.rootItemExpand );
                        }
                        row.appendChild( toggle );

                        var cbLabel = document.createElement( 'label' );
                        cbLabel.className = 'hostwpio-fm-root-item-label';

                        var cb = document.createElement( 'input' );
                        cb.type = 'checkbox';
                        cb.setAttribute( 'data-exclude-path', item.exclude_path );
                        if ( item.noise ) {
                                cb.setAttribute( 'data-noise', '1' );
                        }
                        if ( uneditable || item.noise ) {
                                cb.checked = false;
                                cb.disabled = true;
                        } else {
                                cb.checked = ! isExcludedByPath( item.exclude_path ) && ! isExcludedByAncestor( item.exclude_path );
                                cb.addEventListener( 'change', function () {
                                        setExcluded( item.exclude_path, ! cb.checked );
                                        if ( item.expandable ) {
                                                var childList = wrap.querySelector( '.hostwpio-fm-root-children' );
                                                if ( childList ) {
                                                        childList.querySelectorAll( 'input[type="checkbox"]' ).forEach( function ( childCb ) {
                                                                if ( childCb.getAttribute( 'data-noise' ) === '1' ) {
                                                                        childCb.checked = false;
                                                                        childCb.disabled = true;
                                                                } else if ( ! cb.checked ) {
                                                                        childCb.checked = false;
                                                                } else {
                                                                        var childPath = childCb.getAttribute( 'data-exclude-path' );
                                                                        childCb.checked = ! isExcludedByPath( childPath );
                                                                }
                                                        } );
                                                }
                                        }
                                } );
                                checkboxByExcludePath[ item.exclude_path ] = cb;
                        }
                        cbLabel.appendChild( cb );

                        var icon = document.createElement( 'span' );
                        var iconClass = 'folder' === item.type
                                ? ( item.is_plugin_or_theme ? 'dashicons-admin-plugins' : 'dashicons-category' )
                                : 'dashicons-media-default';
                        icon.className = 'dashicons ' + iconClass;
                        cbLabel.appendChild( icon );

                        var name = document.createElement( 'span' );
                        name.className = 'hostwpio-fm-root-item-name';
                        name.textContent = item.name + ( 'folder' === item.type ? '/' : '' );
                        cbLabel.appendChild( name );

                        var size = document.createElement( 'span' );
                        size.className = 'hostwpio-fm-root-item-size';
                        size.textContent = item.size + ( item.truncated ? '+' : '' );
                        cbLabel.appendChild( size );

                        var badge = badgeFor( item );
                        if ( badge ) {
                                cbLabel.appendChild( badge );
                        } else if ( item.is_plugin_or_theme ) {
                                // An individual plugin/theme, one level inside wp-content/
                                // plugins or /themes — checkable as a whole unit only.
                                var compBadge = document.createElement( 'span' );
                                compBadge.className = 'hostwpio-fm-integrity-chip hostwpio-fm-integrity-chip-neutral';
                                compBadge.textContent = HOSTWPIO_FM.i18n.rootItemWholeUnit;
                                cbLabel.appendChild( compBadge );
                        }

                        row.appendChild( cbLabel );
                        wrap.appendChild( row );

                        if ( item.expandable ) {
                                var childList = document.createElement( 'div' );
                                childList.className = 'hostwpio-fm-root-children';
                                childList.style.display = 'none';
                                wrap.appendChild( childList );

                                var childrenLoaded = false;
                                function toggleExpand() {
                                        var opening = 'none' === childList.style.display;
                                        childList.style.display = opening ? '' : 'none';
                                        toggle.classList.toggle( 'dashicons-arrow-right-alt2', ! opening );
                                        toggle.classList.toggle( 'dashicons-arrow-down-alt2', opening );
                                        if ( opening && ! childrenLoaded ) {
                                                childrenLoaded = true;
                                                childList.innerHTML = '<p class="description hostwpio-fm-root-items-loading">' + HOSTWPIO_FM.i18n.rootItemsLoading + '</p>';
                                                post( 'hostwpio_fm_admin_list_root_items', { path: item.rel } ).then( function ( res ) {
                                                        if ( ! res.success ) {
                                                                childList.innerHTML = '<p class="description">' + HOSTWPIO_FM.i18n.rootItemsError + '</p>';
                                                                childrenLoaded = false;
                                                                return;
                                                        }
                                                        renderInto( childList, res.data.items || [], depth + 1 );
                                                } ).catch( function () {
                                                        childList.innerHTML = '<p class="description">' + HOSTWPIO_FM.i18n.rootItemsError + '</p>';
                                                        childrenLoaded = false;
                                                } );
                                        }
                                }
                                toggle.addEventListener( 'click', toggleExpand );
                                name.style.cursor = 'pointer';
                                name.addEventListener( 'click', toggleExpand );
                        }

                        return wrap;
                }

                function renderInto( target, items, depth ) {
                        target.innerHTML = '';
                        if ( ! items.length ) {
                                var empty = document.createElement( 'p' );
                                empty.className = 'description hostwpio-fm-root-items-loading';
                                empty.textContent = HOSTWPIO_FM.i18n.rootItemsEmpty;
                                target.appendChild( empty );
                                return;
                        }
                        items.forEach( function ( item ) {
                                target.appendChild( buildRow( item, depth ) );
                        } );
                }

                function loadRoot() {
                        if ( rootLoaded ) {
                                return;
                        }
                        rootLoaded = true;
                        checkboxByExcludePath = {};
                        container.innerHTML = '<p class="description hostwpio-fm-root-items-loading">' + HOSTWPIO_FM.i18n.rootItemsLoading + '</p>';
                        post( 'hostwpio_fm_admin_list_root_items', { path: '' } ).then( function ( res ) {
                                if ( ! res.success ) {
                                        container.innerHTML = '<p class="description">' + HOSTWPIO_FM.i18n.rootItemsError + '</p>';
                                        rootLoaded = false;
                                        return;
                                }
                                renderInto( container, res.data.items || [], 0 );
                        } ).catch( function () {
                                container.innerHTML = '<p class="description">' + HOSTWPIO_FM.i18n.rootItemsError + '</p>';
                                rootLoaded = false;
                        } );
                }

                if ( details.open ) {
                        loadRoot();
                }
                details.addEventListener( 'toggle', function () {
                        if ( details.open ) {
                                loadRoot();
                        }
                } );

                // Items were unchecked by editing the textarea directly — keep
                // every currently-rendered checkbox (at any expanded depth) in
                // update if the user edits the textarea by hand afterwards.
                exclusions.addEventListener( 'input', function () {
                        Object.keys( checkboxByExcludePath ).forEach( function ( excludePath ) {
                                checkboxByExcludePath[ excludePath ].checked = ! isExcludedByPath( excludePath );
                        } );
                } );
        } )();

        /* ---------------------------------------------------------------------
         * Integrity Check (optional, independent of the migration job system)
         * ------------------------------------------------------------------- */
        ( function () {
                var startBtn  = $( 'hostwpio-fm-integrity-start' );
                var resetBtn  = $( 'hostwpio-fm-integrity-reset' );
                var progress  = $( 'hostwpio-fm-integrity-progress' );
                var bar       = $( 'hostwpio-fm-integrity-bar' );
                var pct       = $( 'hostwpio-fm-integrity-pct' );
                var label     = $( 'hostwpio-fm-integrity-label' );
                var results   = $( 'hostwpio-fm-integrity-results' );
                var modifiedBanner = $( 'hostwpio-fm-integrity-modified-banner' );
                if ( ! startBtn ) {
                        return; // Card not present on this screen.
                }
                var pollTimer = null;

                var statusMeta = {
                        modified:   { icon: '⚠️', cls: 'hostwpio-fm-integrity-warn', priority: 0 },
                        error:      { icon: '⚠️', cls: 'hostwpio-fm-integrity-warn', priority: 0 },
                        outdated:   { icon: 'ℹ️', cls: 'hostwpio-fm-integrity-info', priority: 1 },
                        not_on_org: { dashicon: 'dashicons-admin-plugins', badge: HOSTWPIO_FM.i18n.badgeNotOnOrg,    badgeCls: 'hostwpio-fm-integrity-chip-neutral', cls: 'hostwpio-fm-integrity-muted', priority: 2 },
                        unchecked:  { dashicon: 'dashicons-warning',       badge: HOSTWPIO_FM.i18n.badgeUnreachable, badgeCls: 'hostwpio-fm-integrity-chip-unknown', cls: 'hostwpio-fm-integrity-muted', priority: 2 },
                        skipped:    { dashicon: 'dashicons-shield-alt',    badge: HOSTWPIO_FM.i18n.badgeSkipped,     badgeCls: 'hostwpio-fm-integrity-chip-neutral', cls: 'hostwpio-fm-integrity-muted', priority: 2 },
                        verified:   { icon: '✅', cls: 'hostwpio-fm-integrity-ok', priority: 3 },
                        version_ok: { icon: '✅', cls: 'hostwpio-fm-integrity-ok', priority: 3 }
                };

                // Warnings/needs-attention first, "not checked" items in the
                // middle, clean green checkmarks last.
                // A row counts as "actionable" if there's anything worth doing:
                // a modified/error finding or a newer version
                // available — these all float to the very top, with modified/
                // error ranked most urgent within that group.
                function actionRank( r ) {
                        if ( 'modified' === r.status || 'error' === r.status ) {
                                return 0;
                        }
                        if ( r.update_available ) {
                                return 2;
                        }
                        return null; // Not actionable.
                }

                function sortedResults( list ) {
                        return ( list || [] ).map( function ( r, i ) {
                                return { r: r, i: i };
                        } ).sort( function ( a, b ) {
                                var actionA = actionRank( a.r );
                                var actionB = actionRank( b.r );
                                var isActionableA = null !== actionA;
                                var isActionableB = null !== actionB;
                                if ( isActionableA !== isActionableB ) {
                                        return isActionableA ? -1 : 1;
                                }
                                if ( isActionableA && actionA !== actionB ) {
                                        return actionA - actionB;
                                }
                                var pa = ( statusMeta[ a.r.status ] || {} ).priority;
                                var pb = ( statusMeta[ b.r.status ] || {} ).priority;
                                pa = 'number' === typeof pa ? pa : 4;
                                pb = 'number' === typeof pb ? pb : 4;
                                if ( pa !== pb ) {
                                        return pa - pb;
                                }
                                return a.i - b.i; // Stable within the same group.
                        } ).map( function ( x ) {
                                return x.r;
                        } );
                }

                function renderResults( data ) {
                        progress.style.display = 'running' === data.status ? '' : 'none';
                        if ( data.progress && data.progress.total ) {
                                // Real progress is known — swap the "something's happening"
                                // animation for the actual percentage.
                                bar.classList.remove( 'hostwpio-fm-indeterminate' );
                                var p = data.progress.percent || 0;
                                bar.style.width = Math.max( 2, p ) + '%';
                                pct.textContent = p + '%';
                                label.textContent = data.progress.done + ' / ' + data.progress.total + ' checked…';
                        } else if ( 'running' === data.status ) {
                                bar.classList.add( 'hostwpio-fm-indeterminate' );
                                pct.textContent = '';
                                label.textContent = HOSTWPIO_FM.i18n.integrityStarting;
                        }

                        results.innerHTML = '';

                        // The "what does modified mean" explanation applies
                        // equally to every modified item — show it ONCE above
                        // the list instead of repeating it on every row.
                        var sorted = sortedResults( data.results );
                        var anyModified = sorted.some( function ( r ) { return 'modified' === r.status; } );
                        if ( modifiedBanner ) {
                                modifiedBanner.style.display = anyModified ? '' : 'none';
                                if ( anyModified ) {
                                        // Built with real DOM nodes (never innerHTML) so the
                                        // bold lead-in is safe regardless of what the
                                        // translated string ever contains.
                                        var bannerP = modifiedBanner.querySelector( 'p' );
                                        bannerP.innerHTML = '';
                                        var lead = document.createElement( 'strong' );
                                        lead.textContent = HOSTWPIO_FM.i18n.modifiedExplainLead;
                                        bannerP.appendChild( lead );
                                        bannerP.appendChild( document.createTextNode( ' ' + HOSTWPIO_FM.i18n.modifiedExplainRest ) );
                                }
                        }

                        sorted.forEach( function ( r ) {
                                var meta = statusMeta[ r.status ] || { icon: '·', cls: '' };
                                var row = document.createElement( 'div' );
                                row.className = 'hostwpio-fm-integrity-row ' + meta.cls;

                                var headRow = document.createElement( 'div' );
                                headRow.className = 'hostwpio-fm-integrity-head';

                                var nameWrap = document.createElement( 'span' );
                                nameWrap.className = 'hostwpio-fm-integrity-name';
                                if ( meta.dashicon ) {
                                        var dicon = document.createElement( 'span' );
                                        dicon.className = 'dashicons ' + meta.dashicon;
                                        nameWrap.appendChild( dicon );
                                }
                                var title = document.createElement( 'strong' );
                                title.textContent = ( meta.icon ? meta.icon + ' ' : '' ) + r.name + ( r.version ? ' (' + r.version + ')' : '' );
                                nameWrap.appendChild( title );

                                // "Update available" is INDEPENDENT of modified/verified
                                // — an outdated-but-unmodified item is just stale, worth
                                // knowing before migrating. Shown as "New version: x.x.x"
                                // text plus an "Update →" link straight to WordPress's
                                // own Plugins/Themes/Updates screen, where core generates
                                // its own always-fresh "Update Now" nonce. Deliberately
                                // NOT a pre-baked nonce URL of our own — a stored nonce
                                // could go stale.
                                if ( r.update_available ) {
                                        var updateWrap = document.createElement( 'span' );
                                        updateWrap.className = 'hostwpio-fm-integrity-update-wrap';
                                        var updateText = document.createElement( 'span' );
                                        updateText.className = 'hostwpio-fm-integrity-update-chip';
                                        updateText.textContent = true === r.update_available
                                                ? HOSTWPIO_FM.i18n.updateAvailable
                                                : HOSTWPIO_FM.i18n.updateAvailableTo.replace( '%s', r.update_available );
                                        updateWrap.appendChild( updateText );
                                        if ( r.update_link ) {
                                                var updateBtn = document.createElement( 'a' );
                                                updateBtn.className = 'button button-small hostwpio-fm-integrity-update-btn';
                                                updateBtn.href = r.update_link;
                                                updateBtn.title = HOSTWPIO_FM.i18n.updateButtonTitle;
                                                updateBtn.textContent = HOSTWPIO_FM.i18n.updateButton;
                                                updateWrap.appendChild( updateBtn );
                                        }
                                        nameWrap.appendChild( updateWrap );
                                }
                                headRow.appendChild( nameWrap );

				if ( meta.badge ) {
					// Compact, scannable chip matching the tier badges
					// elsewhere.
					var chip = document.createElement( 'span' );
					chip.className = 'hostwpio-fm-integrity-chip ' + ( meta.badgeCls || '' );
					chip.textContent = meta.badge;
					chip.title = r.message || '';
					headRow.appendChild( chip );
				} else if ( r.message && 'modified' !== r.status ) {
					// "modified" messages are potentially long,
					// comma-separated file-path lists (e.g. "Modified:
					// wp-content/plugins/.../very/deep/nested/path.php, ...")
					// — real WordPress plugin paths routinely run 60-100+
					// characters each, and this header row is a flex
					// container with no width constraint and a
					// white-space:nowrap sibling. Putting that full string
					// here blew out the row's width and broke the whole
					// card's layout on real sites with deeply-nested
					// modified files. "modified" already gets that SAME
					// message rendered properly, with word-wrapping, in the
					// .hostwpio-fm-integrity-detail box below — so skip the
					// duplicate, layout-breaking copy here. Every other
					// status (including "error", whose message is always
					// the single fixed-length "Unknown item type." string)
					// keeps the short header text as before.
					var msg = document.createElement( 'span' );
					msg.className = 'hostwpio-fm-integrity-msg';
					msg.textContent = ' — ' + r.message;
					headRow.appendChild( msg );
                                }
                                row.appendChild( headRow );

                                // "Modified" rows get the specific diff detail.
                                // Core gets a link to WordPress's own re-install
                                // screen; plugins/themes are informational only
                                // (users can reinstall via Dashboard → Updates).
                                if ( 'modified' === r.status ) {
                                        if ( r.message ) {
                                                var detail = document.createElement ( 'p' );
                                                detail.className = 'hostwpio-fm-integrity-detail';
                                                detail.textContent = r.message;
                                                row.appendChild( detail );
                                        }

                                        if ( r.core_fix_url ) {
                                                // Core gets a link to WordPress's own
                                                // "Re-install Now" screen instead of
                                                // duplicating that logic here.
                                                var coreActions = document.createElement( 'div' );
                                                coreActions.className = 'hostwpio-fm-integrity-fix-row';
                                                var coreLink = document.createElement( 'a' );
                                                coreLink.className = 'button button-small hostwpio-fm-integrity-corelink-btn';
                                                coreLink.href = r.core_fix_url;
                                                coreLink.textContent = HOSTWPIO_FM.i18n.coreFixButton;
                                                coreActions.appendChild( coreLink );
                                                var coreNote = document.createElement( 'span' );
                                                coreNote.className = 'hostwpio-fm-integrity-fix-note';
                                                coreNote.textContent = HOSTWPIO_FM.i18n.coreFixNote;
                                                coreActions.appendChild( coreNote );
                                                row.appendChild( coreActions );
                                        }
                                }

                                results.appendChild( row );
                        } );

                        resetBtn.style.display = ( data.results && data.results.length ) ? '' : 'none';
                        startBtn.disabled = 'running' === data.status;
                        startBtn.textContent = 'running' === data.status
                                ? HOSTWPIO_FM.i18n.integrityRunning
                                : HOSTWPIO_FM.i18n.integrityStart;

                        if ( 'running' === data.status ) {
                                if ( ! pollTimer ) {
                                        pollTimer = setInterval( poll, 2500 );
                                }
                        } else if ( pollTimer ) {
                                clearInterval( pollTimer );
                                pollTimer = null;
                        }
                }

                function poll() {
                        post( 'hostwpio_fm_admin_integrity_status', {} ).then( function ( res ) {
                                if ( res.success ) {
                                        renderResults( res.data );
                                }
                        } ).catch( function () {
                                // Transient network/host hiccup: stay quiet, try again on
                                // the next scheduled poll rather than getting stuck.
                        } );
                }

                startBtn.addEventListener( 'click', function () {
                        startBtn.disabled = true;
                        startBtn.textContent = HOSTWPIO_FM.i18n.integrityRunning;
                        resetBtn.style.display = 'none';
                        results.innerHTML = '';

                        // Show activity the instant the click happens — the first
                        // round-trip talks to WordPress.org for core checksums and
                        // can take a couple of seconds, so don't leave the button as
                        // the only sign anything is happening.
                        progress.style.display = '';
                        bar.classList.add( 'hostwpio-fm-indeterminate' );
                        pct.textContent = '';
                        label.textContent = HOSTWPIO_FM.i18n.integrityStarting;

                        post( 'hostwpio_fm_admin_integrity_start', {} ).then( function ( res ) {
                                if ( ! res.success ) {
                                        startBtn.disabled = false;
                                        startBtn.textContent = HOSTWPIO_FM.i18n.integrityStart;
                                        bar.classList.remove( 'hostwpio-fm-indeterminate' );
                                        progress.style.display = 'none';
                                        alert( res.data && res.data.message ? res.data.message : 'Error' );
                                        return;
                                }
                                bar.classList.remove( 'hostwpio-fm-indeterminate' );
                                renderResults( res.data );
                        } ).catch( function () {
                                startBtn.disabled = false;
                                startBtn.textContent = HOSTWPIO_FM.i18n.integrityStart;
                                bar.classList.remove( 'hostwpio-fm-indeterminate' );
                                progress.style.display = 'none';
                                alert( HOSTWPIO_FM.i18n.integrityError );
                        } );
                } );

                resetBtn.addEventListener( 'click', function () {
                        post( 'hostwpio_fm_admin_integrity_reset', {} ).then( function () {
                                results.innerHTML = '';
                                resetBtn.style.display = 'none';
                                progress.style.display = 'none';
                                bar.classList.remove( 'hostwpio-fm-indeterminate' );
                        } ).catch( function () {
                                alert( HOSTWPIO_FM.i18n.integrityError );
                        } );
                } );

                // Resume polling if a check was already running (page refresh).
                poll();
        } )();

        /* Resume polling if a job already exists (covers page refresh) */
        startPolling();
} )();
