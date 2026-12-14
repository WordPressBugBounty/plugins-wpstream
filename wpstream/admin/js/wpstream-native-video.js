/*
 * Editor video panel: the shared video source component, plus native WordPress saves.
 * The block editor saves through post meta edits; the classic editor and the WooCommerce product form
 * post the panel's fields, and keep the loaded source when the entered URL is not accepted.
 */
(function ($, wp) {
    'use strict';
    const config = window.wpstreamNativeVideo;
    if (!config) return;
    function mount(panel, persist) {
        if (!panel || panel.dataset.mounted) return;
        panel.dataset.mounted = 'true';
        const find = selector => panel.querySelector(selector);
        const mode = find('[data-video-mode]'), source = find('[data-video-recording]');
        const external = find('[data-video-external]'), type = find('[name=wpstream_product_type]');
        const captions = find('[data-video-captions]');
        // The source the page was loaded with: the one a form keeps when the entered URL is not accepted.
        const productField = document.getElementById('_movie_url');
        const loaded = {type: type.value, external: external.value, recording: productField ? productField.value : source.value};
        if (config.block) {
            const meta = wp.data.select('core/editor').getEditedPostAttribute('meta') || {};
            source.value = config.preset || meta.wpstream_free_video || '';
            external.value = meta.wpstream_free_video_external || '';
            captions.value = meta.wpstream_closed_captions_file || '';
            mode.value = meta.wpstream_product_type === '3' ? 'external' : (source.value ? 'recording' : 'upload');
        }
        /**
         * Store the source the panel shows: in the WooCommerce file field on products, or in the post's
         * edited meta in the block editor. A source that is not ready keeps the saved one in place.
         *
         * @return {void}
         */
        function save() {
            // An empty cloud source is never a replacement: the video keeps the source it has until a file
            // is chosen or uploaded. Captions are saved on their own meanwhile.
            if (mode.value !== 'external' && !source.value) {
                if (!config.product) persist({wpstream_closed_captions_file: captions.value});
                return;
            }
            // The hidden type field follows the chosen source: external (3) or cloud (2).
            type.value = mode.value === 'external' ? '3' : '2';
            // Products save the file through WooCommerce's own field, which the product form posts.
            if (config.product) {
                const field = document.getElementById('_movie_url');
                const recording = type.value === '3' ? '' : source.value;
                if (field) { if (![...field.options].some(o => o.value === recording)) field.add(new Option(recording, recording)); $(field).val(recording).trigger('change'); }
            } else if (type.value === '3' && !videoSource.externalReady()) {
                // A URL the preview has rejected, or not yet checked, is not a replacement: the source last
                // saved is kept in the edits, so a save keeps it. Captions are saved on their own meanwhile.
                // The classic editor has no edits to hold: its submit handler below keeps the source instead.
                if (!config.block) return;
                const savedMeta = wp.data.select('core/editor').getCurrentPostAttribute('meta') || {};
                persist({wpstream_product_type: savedMeta.wpstream_product_type || '', wpstream_free_video: savedMeta.wpstream_free_video || '', wpstream_free_video_external: savedMeta.wpstream_free_video_external || '', wpstream_closed_captions_file: captions.value});
            } else {
                // The canonical form of the URL is saved, so a YouTube address names the video that was checked.
                persist({wpstream_product_type: type.value, wpstream_free_video: type.value === '2' ? source.value : '', wpstream_free_video_external: type.value === '3' ? videoSource.externalValue() : '', wpstream_closed_captions_file: captions.value});
            }
        }
        // Set once the person edits the source; the check's answer then saves the URL it has cleared.
        let edited = false;
        /**
         * Save a change the person made, and keep the toolbar's name in step with the source.
         *
         * @param {boolean} changed True when the person changed the source; false for a check's answer or the first update.
         */
        const videoSource = WpStreamVideoSource.mount(find('[data-video-source]'), changed => {
            // Remember that the person has edited the source at least once.
            edited = edited || changed;
            // A URL check answers without a change of its own, so its answer saves too once the person has edited.
            if (changed || (edited && !config.product && mode.value === 'external')) save();
            // The toolbar names the chosen file, or says the video is external.
            find('[data-video-filename]').textContent = mode.value === 'external' ? 'External video' : source.value || 'Choose a video';
        });
        // The classic editor and the product form post the visible fields, so a URL the preview has not
        // accepted is swapped for the loaded source at submit. Captions and every other field post as they are.
        const form = panel.closest('form');
        if (!config.block && form) {
            form.addEventListener('submit', () => {
                if (mode.value !== 'external' || videoSource.externalReady()) return;
                type.value = loaded.type;
                external.value = loaded.external;
                // The recording goes back too: WooCommerce's file field on products, the panel's own select in the classic editor.
                (productField || source).value = loaded.recording;
            });
        }
        if (config.product) {
            // WordPress prints the panel above the editor, so on products it is moved directly under Product data.
            // Dragging another box can land between the two, so the position is restored after every drag.
            function placeUnderProductData() {
                const productData = document.getElementById('woocommerce-product-data');
                if (productData && productData.nextElementSibling !== panel) productData.after(panel);
            }
            placeUnderProductData();
            $('.meta-box-sortables').on('sortstop', placeUnderProductData);
            function productVisibility() {
                const productType = $('#product-type').val();
                panel.hidden = !(productType === 'video_on_demand' || (productType === 'subscription' && $('#_subscript_live_event').val() === 'no'));
                panel.querySelectorAll('input,select,button').forEach(input => { input.disabled = panel.hidden; });
                $('._movie_url_field').toggle(panel.hidden);
            }
            if (new URLSearchParams(location.search).get('product_type') === 'video_on_demand' || config.preset) $('#product-type').val('video_on_demand').trigger('change');
            productVisibility();
            if (!panel.hidden) save();
            // Bound after the first reveal above, so only a type the person selects scrolls the page.
            $('#product-type,#_subscript_live_event').on('change', function () {
                const comingBack = panel.hidden;
                productVisibility();
                // The panel sits below Product data, so bring it into view when it appears, clear of the admin bar.
                if (comingBack && !panel.hidden) window.scrollTo({top: panel.getBoundingClientRect().top + window.scrollY - 60, behavior: 'smooth'});
            });
        }
        window.WpStreamUtils?.initializeUpload(panel.ownerDocument);
        if (config.preset && config.block) save();
        videoSource.refresh();
        // Gutenberg may unmount its iframe panel, so it can be mounted again.
        return () => { delete panel.dataset.mounted; };
    }
    if (config.block && !config.product) {
        const {createElement: h, useEffect, useRef} = wp.element;
        wp.blocks.registerBlockType('wpstream/video-source', {
            apiVersion: 2, title: 'Video source and preview', icon: 'video-alt3', category: 'media',
            supports: {html: false, multiple: false, reusable: false},
            edit: function () {
                const ref = useRef();
                useEffect(() => mount(ref.current.querySelector('.editor-video-panel'), meta => wp.data.dispatch('core/editor').editPost({meta})), []);
                return h('div', {...wp.blockEditor.useBlockProps({className: 'wpstream-native-video-block'}), ref}, h(wp.element.RawHTML, null, config.html));
            }, save: () => null
        });
        /**
         * Editor plugin that adds the locked video source block at the top of the post once the editor is ready.
         *
         * @return {null} Renders nothing itself.
         */
        wp.plugins.registerPlugin('wpstream-native-video-panel', {render: function () {
            // The post's blocks and whether the editor has finished loading.
            const {blocks, ready} = wp.data.useSelect(select => ({blocks: select('core/block-editor').getBlocks(), ready: select('core/editor').__unstableIsEditorReady()}), []);
            const {insertBlocks, __unstableMarkNextChangeAsNotPersistent: notAnEdit} = wp.data.useDispatch('core/block-editor');
            const registry = wp.data.useRegistry();
            useEffect(() => {
                // Wait for the editor, and add the panel only once.
                if (!ready || registry.select('core/block-editor').getBlocks().some(b => b.name === 'wpstream/video-source')) return;
                // Opening a video is not an edit, so adding its panel must not trigger an unsaved changes warning.
                notAnEdit();
                // The panel goes first and cannot be moved or removed; an empty post also gets a paragraph to type in.
                insertBlocks([wp.blocks.createBlock('wpstream/video-source', {lock: {move: true, remove: true}}), ...(blocks.length ? [] : [wp.blocks.createBlock('core/paragraph')])], 0, undefined, false);
            }, [ready, blocks]);
            return null;
        }});
    } else { $(function () { mount(document.querySelector('.editor-video-panel'), () => {}); }); }
})(jQuery, window.wp);
