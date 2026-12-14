/*
 * Behaviour of the one video source component: which controls show for the chosen source,
 * the preview, captions, and picking up a finished upload. New Video and both editors mount it and
 * react to its changes for what only they do, such as saving or a suggested title.
 */
window.WpStreamVideoSource = {
    /**
     * Wire one component.
     *
     * @param {HTMLElement} root [data-video-source] element.
     * @param {function(boolean)} onChange Runs after every update; true when the person changed the source.
     * @return {{refresh: function(boolean=), externalUrl: function(): ?URL, externalReady: function(): boolean, externalValue: function(): string}} Refresh runs the first update once the screen has set its values.
     */
    mount(root, onChange) {
        const find = selector => root.querySelector(selector);
        const mode = find('[data-video-mode]'), source = find('[data-video-recording]'), external = find('[data-video-external]');
        const stage = find('[data-video-stage]'), preview = find('video'), placeholder = find('[data-video-placeholder]'), notice = find('[data-video-source-notice]'), loading = find('[data-video-loading]');
        const captions = find('[data-video-captions]'), removeCaptions = find('[data-caption-remove]');
        const text = root.dataset;
        let request = 0;
        // True once the entered URL is known to be a video the site can play; every update starts again from false.
        let externalPlayable = false;
        // Ends a check that gets no answer, so Publish is never left waiting for good.
        let checkTimer = 0;

        /** Accept only absolute web URLs; native URL inputs also accept unsafe schemes. */
        function externalUrl() {
            try {
                const url = new URL(external.value.trim());
                return ['http:', 'https:'].includes(url.protocol) ? url : null;
            } catch (_) { return null; }
        }

        /**
         * Name the kind of stream a URL is, by the same rule the site's player uses to pick how to play it
         * (getSrc in public/js/wpstream-player.js; that file is not loaded here, so the rule is repeated).
         * HLS streams and YouTube videos play in the site's player, not in this preview.
         *
         * @param {string} url Absolute URL.
         * @return {?string} 'hls', 'youtube', or null for a file the preview can load itself.
         */
        function streamKind(url) {
            // A playlist address ends in .m3u8.
            if (url.endsWith('.m3u8')) return 'hls';
            // Any address on a YouTube host is a YouTube video; everything else is a plain file.
            return /^(https?:)?\/\/(www\.|m\.)?(youtube\.com|youtube-nocookie\.com|youtu\.be)\//i.test(url) ? 'youtube' : null;
        }

        /**
         * The id of the one video a YouTube URL names, read from the place each address form keeps it:
         * the first path part on youtu.be, the "v" parameter of /watch, or the part after /embed/ or /v/.
         * These are the forms the player's YouTube engine plays (parseUrl in public/js/youtube.min.js);
         * id-like text anywhere else in the URL, such as a fragment or another parameter, names no video.
         *
         * @param {URL} url Address already known to be on a YouTube host.
         * @return {string} The 11-character id, or '' when the URL names no video.
         */
        function youtubeId(url) {
            // parts[0] is the empty text before the first slash.
            const parts = url.pathname.split('/');
            let id = '';
            // Short links: youtu.be/<id>.
            if (/^youtu\.be$/i.test(url.hostname)) id = parts[1];
            // Watch pages: /watch?v=<id>.
            else if (parts[1] === 'watch') id = url.searchParams.get('v');
            // Embeds: /embed/<id> or /v/<id>.
            else if (parts[1] === 'embed' || parts[1] === 'v') id = parts[2];
            // Only an 11-character id of the allowed characters names a video.
            return /^[A-Za-z0-9_-]{11}$/.test(id || '') ? id : '';
        }

        /**
         * The one address a YouTube URL is saved as: the watch page of the id that was checked. The
         * player's parser can pick a later "v" parameter than the one checked, so nothing else from the
         * pasted URL is kept, except a start time in whole seconds, which the player reads as "start=".
         *
         * @param {URL} url Address already known to be on a YouTube host.
         * @return {string} The canonical address, or '' when the URL names no video.
         */
        function canonicalYoutube(url) {
            // The id comes from the same reading the check uses, so the saved video is the checked one.
            const id = youtubeId(url);
            if (!id) return '';
            // A start time ("start=90", "t=90" or "t=90s") is kept as "start=", the only form the player reads.
            const start = (url.searchParams.get('start') || url.searchParams.get('t') || '').match(/^(\d+)s?$/);
            return 'https://www.youtube.com/watch?v=' + id + (start ? '&start=' + start[1] : '');
        }

        /**
         * Whether a playlist lists something a player can fetch: a segment (#EXTINF and its address)
         * or a variant stream (#EXT-X-STREAM-INF and its address). Other tags may sit between the two.
         *
         * @param {string} body Text the stream address returned.
         * @return {boolean}
         */
        function listsMedia(body) {
            // Windows line endings are dropped so the line pattern below sees plain newlines.
            body = body.replace(/\r/g, '');
            // A playlist starts with #EXTM3U and has a segment or variant tag followed by its address line.
            return body.trimStart().startsWith('#EXTM3U') && /^#(EXTINF|EXT-X-STREAM-INF):[^\n]*\n(#[^\n]*\n)*[^#\s][^\n]*/m.test(body);
        }

        /**
         * Record the result of checking the entered URL, and let the screen update its Publish button.
         * A definite no blocks publishing with the reason. A check that gave no definite answer (blocked,
         * unanswered, or a busy server) proves nothing, so publishing stays possible, with a warning.
         *
         * @param {string} outcome 'playable', 'failed' or 'unknown'.
         * @param {string} playableNotice What to say about a playable URL; streams cannot be previewed here.
         */
        function classify(outcome, playableNotice = text.textExternalError) {
            // An answer arrived, so the ten-second limit no longer applies.
            clearTimeout(checkTimer);
            // Only a definite "not a video" blocks publishing.
            externalPlayable = outcome !== 'failed';
            // Each outcome shows its own message under the preview.
            notice.textContent = {playable: playableNotice, failed: text.textExternalBroken, unknown: text.textExternalUnchecked}[outcome];
            // Let the screen re-read externalReady(); the person changed nothing.
            onChange(false);
        }

        /**
         * Give the check of the current URL about ten seconds. With no answer by then it counts as
         * unknown; an answer that still arrives later replaces that.
         *
         * @param {number} version The update this check belongs to.
         */
        function boundCheck(version) {
            // The timer only counts while this check's URL is still the one in the field.
            checkTimer = setTimeout(() => { if (version === request) classify('unknown'); }, 10000);
        }

        /**
         * Ask a stream's own address whether there is something to play, and classify the answer.
         * The request carries no cookies and no referrer. An answer for a URL that has since been replaced is dropped.
         *
         * @param {string} address Address to ask.
         * @param {number} version The update this check belongs to.
         * @param {function(Response): (boolean|Promise<boolean>)} playable Decides from a successful answer.
         */
        function checkStream(address, version, playable) {
            // Start the ten-second limit before asking.
            boundCheck(version);
            fetch(address, {credentials: 'omit', referrerPolicy: 'no-referrer'})
                .then(response => {
                    // A successful answer: the caller decides from its content whether there is something to play.
                    if (response.ok) return Promise.resolve(playable(response)).then(yes => yes ? 'playable' : 'failed');
                    // "Too many requests" and server errors say nothing about the video; any other refusal means it is not there.
                    return response.status === 429 || response.status >= 500 ? 'unknown' : 'failed';
                })
                // A blocked or failed request proves nothing either way.
                .catch(() => 'unknown')
                // Only the answer for the URL still in the field is used.
                .then(outcome => { if (version === request) classify(outcome); });
        }

        /**
         * The address the entered URL is saved as. A YouTube address becomes the canonical watch address
         * of the id the check reads, so what is saved names exactly the video that was checked; any other
         * URL is saved as typed.
         *
         * @return {string}
         */
        function externalValue() {
            const url = externalUrl();
            // Only a YouTube address that names a video has a canonical form.
            const canonical = url && streamKind(url.href) === 'youtube' ? canonicalYoutube(url) : '';
            // Anything without a canonical form is saved exactly as typed.
            return canonical || external.value;
        }

        /**
         * Show the saved form of the entered URL in the field. Never runs while the person types, so a
         * start time can still be typed after a complete id; it runs when they leave the field and
         * before the form is sent.
         */
        function canonicalizeField() {
            const value = externalValue();
            // Rewrite the field only on the URL source, and only when the saved form differs.
            if (mode.value === 'external' && value !== external.value) external.value = value;
        }

        /** Whether the entered URL may be published: a stream address, or a file the preview has loaded. */
        function externalReady() {
            // Set by classify() from the last check of the URL now in the field.
            return externalPlayable;
        }

        /** While a recording loads, its message takes the place of the placeholder in the preview box. */
        function showLoading(active) {
            loading.hidden = !active;
            placeholder.hidden = active;
        }

        /** Put the captions file on the preview, and offer Remove only when there is one. */
        function renderCaptions() {
            preview.querySelector('track')?.remove();
            removeCaptions.hidden = !captions.value;
            if (!captions.value) return;
            const track = root.ownerDocument.createElement('track');
            track.kind = 'captions'; track.label = 'Captions'; track.src = captions.value; track.default = true;
            preview.append(track);
        }

        /** Change the captions the way typing does, so the preview, saves and drafts all follow. */
        function setCaptions(url) {
            captions.value = url;
            captions.dispatchEvent(new Event('change', {bubbles: true}));
        }

        /**
         * Show the controls for the chosen source, then load its preview. An external URL is checked
         * here too, and stays unpublishable until that check answers.
         *
         * @param {boolean} [changed=false] True when the person changed the source.
         * @return {Promise<void>}
         */
        async function refresh(changed = false) {
            const version = ++request;
            // Nothing is publishable until the entered URL has been checked below.
            externalPlayable = false;
            clearTimeout(checkTimer);
            preview.pause(); preview.removeAttribute('src'); preview.load(); preview.hidden = true;
            showLoading(false); notice.textContent = '';
            find('[data-video-upload-fields]').hidden = mode.value !== 'upload';
            find('[data-video-recording-fields]').hidden = mode.value !== 'recording';
            find('[data-video-external-fields]').hidden = mode.value !== 'external';
            // An upload has nothing to preview until its file is ready.
            stage.hidden = mode.value === 'upload' && !source.value;
            renderCaptions();
            onChange(changed);
            if (mode.value === 'external') {
                const url = externalUrl();
                if (!url) {
                    // Not a web address: say so, unless the field is simply empty.
                    if (external.value.trim()) notice.textContent = text.textInvalidUrl;
                    return;
                }
                // How the URL is checked depends on what kind of address it is.
                const kind = streamKind(url.href);
                // A YouTube address must name one video (a channel or the home page is not a video), and
                // YouTube's public lookup must know that video. The lookup is sent the video address only.
                if (kind === 'youtube') {
                    const id = youtubeId(url);
                    // No video id: a definite no, without asking YouTube.
                    if (!id) {
                        classify('failed');
                        return;
                    }
                    // Only the video's own address is sent: nothing else from the pasted URL leaves the site.
                    checkStream('https://www.youtube.com/oembed?url=' + encodeURIComponent('https://www.youtube.com/watch?v=' + id) + '&format=json', version, () => true);
                    return;
                }
                // An HLS address must return a playlist that lists at least one segment or variant stream.
                if (kind === 'hls') {
                    checkStream(url.href, version, response => response.text().then(listsMedia));
                    return;
                }
                // Any other URL is a file: the preview loads it and its result decides.
                boundCheck(version);
                // Load the file into the preview, which replaces the placeholder.
                preview.src = url.href;
                preview.hidden = false;
                placeholder.hidden = true;
                return;
            }
            if (!source.value) return;
            showLoading(true);
            try {
                const data = await jQuery.ajax({url: ajaxurl, type: 'POST', dataType: 'json', data: {
                    action: 'wpstream_get_download_link', video_name: source.value,
                    security: wpstream_admin_control_vars.recordings_nonce
                }});
                if (version !== request) return;
                if (!data.success || !data.url || !/^https?:\/\//i.test(data.url)) throw new Error();
                loading.hidden = true; preview.src = data.url; preview.hidden = false;
            } catch (_) { if (version === request) { showLoading(false); notice.textContent = text.textPreviewError; } }
        }

        mode.addEventListener('change', () => {
            // Upload starts with no file: a file picked from the list before is not carried along unseen.
            if (mode.value === 'upload') source.value = '';
            refresh(true);
        });
        source.addEventListener('change', () => refresh(true));
        external.addEventListener('input', () => refresh(true));
        // Leaving the field shows the saved form; the check already ran on that same id, so nothing reloads.
        external.addEventListener('change', canonicalizeField);
        // A form sent without leaving the field (Enter) still submits the saved form. The field may sit
        // outside its form and join it by the form attribute, which external.form follows.
        external.form?.addEventListener('submit', canonicalizeField);
        preview.addEventListener('error', () => {
            // A stored media file that fails only gets the preview message.
            if (mode.value !== 'external') {
                notice.textContent = text.textPreviewError;
                return;
            }
            // A file the browser cannot decode, or in no format it knows, is not a video. A download
            // that broke on the way says nothing about the file.
            classify(preview.error && preview.error.code >= 3 ? 'failed' : 'unknown');
        });
        // The preview loaded the entered URL, so it is a video: the screen may now publish it.
        preview.addEventListener('loadedmetadata', () => {
            // A stored media file needs no check.
            if (mode.value !== 'external') return;
            // A loaded file needs no message, since the preview itself shows it.
            classify('playable', '');
        });
        captions.addEventListener('change', () => { renderCaptions(); onChange(true); });
        find('[data-caption-picker]').addEventListener('click', () => {
            const frame = wp.media({title: text.textCaptionsTitle, multiple: false, library: {type: 'text/vtt'}});
            frame.on('select', () => {
                const file = frame.state().get('selection').first().toJSON();
                if (/\.vtt(?:[?#]|$)/i.test(file.url)) { notice.textContent = ''; setCaptions(file.url); }
                else { notice.textContent = text.textCaptionsType; }
            });
            frame.open();
        });
        removeCaptions.addEventListener('click', () => setCaptions(''));
        // A finished upload joins the list of stored files, and becomes the selected video only while
        // Upload is still the chosen source. A source the person chose meanwhile stays as they left it.
        document.addEventListener('wpstream:recording-ready', event => {
            // Ignore an event without a file name, or one that arrives after this panel left the page.
            const name = event.detail && event.detail.name;
            if (typeof name !== 'string' || !name || !root.isConnected) return;
            // Add the file to the list once.
            if (!Array.from(source.options).some(option => option.value === name)) source.add(new Option(name, name));
            // Another source was chosen meanwhile: leave it as it is.
            if (mode.value !== 'upload') return;
            // Select the uploaded file and load its preview.
            source.value = name;
            refresh(true);
        });
        // The uploader is printed by the server, so an allowance that comes back cannot show it here.
        // Once the quota poll reports the allowance the blocker waits for, the blocker offers a reload instead.
        document.addEventListener('wpstream:quota-updated', event => {
            // The blocker names the quota field it waits for; do nothing until that field is above zero.
            const blocker = find('[data-upload-needs]');
            if (!blocker || !(Number(event.detail && event.detail[blocker.dataset.uploadNeeds]) > 0)) return;
            // Stop waiting, so a later poll does not add a second button.
            blocker.removeAttribute('data-upload-needs');
            // Replace the reason with the "allowance is back" message.
            blocker.classList.add('is-refilled');
            blocker.textContent = blocker.dataset.textRefilled + ' ';
            // Add a Reload button, since only a new page load prints the uploader.
            const reload = root.ownerDocument.createElement('button');
            reload.type = 'button';
            reload.className = 'button';
            reload.textContent = blocker.dataset.textReload;
            reload.addEventListener('click', () => location.reload());
            blocker.append(reload);
        });
        return {refresh, externalUrl, externalReady, externalValue};
    }
};
