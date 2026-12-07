(function (wp) {
    'use strict';
    const { registerBlockType } = wp.blocks;
    const { useBlockProps } = wp.blockEditor;
    const { TextControl } = wp.components;
    const { createElement: el } = wp.element;
    const { __ } = wp.i18n;
    const domain = 'tickloom-notification-promo-bars';
    registerBlockType('tickloom/promo-bar', {
        title: __('Tickloom Promo Bar', domain), icon: 'megaphone', category: 'widgets',
        attributes: { campaignId: { type: 'number', default: 0 } },
        edit({ attributes, setAttributes }) {
            return el('div', useBlockProps(), el(TextControl, {
                label: __('Tickloom bar campaign ID', domain), type: 'number', min: 1,
                help: __('Find the ID in the campaign’s Appearance tab. Set its position to “In a Tickloom Promo Bar block”.', domain),
                value: attributes.campaignId || '', onChange: value => {
                    const id = Number(value);
                    setAttributes({ campaignId: Number.isSafeInteger(id) && id > 0 ? id : 0 });
                }
            }));
        },
        save() { return null; }
    });
})(window.wp);
