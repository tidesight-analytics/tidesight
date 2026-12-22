// The block "Popular posts" in the editor; the server draws it (Posts::popular()).
((wp) => {
  'use strict';
  const { createElement: h, Fragment } = wp.element, { InspectorControls, useBlockProps } = wp.blockEditor, { PanelBody, RangeControl, ToggleControl, CheckboxControl, BaseControl } = wp.components, { __ } = wp.i18n;
  const Types = ({ value, onChange }) => { // one or several, as the shortcode takes them: "post,page"
    const chosen = value.split(',').map((t) => t.trim()).filter(Boolean);
    return h(BaseControl, { __nextHasNoMarginBottom: true }, h(BaseControl.VisualLabel, {}, __('Content types', 'tidesight')), (window.tidesightTypes || []).map(([name, label]) => h(CheckboxControl, { key: name, label, __nextHasNoMarginBottom: true,
      checked: chosen.includes(name), disabled: chosen.length === 1 && chosen[0] === name, onChange: (on) => onChange((on ? [...chosen, name] : chosen.filter((t) => t !== name)).join(',')) })));
  };
  wp.blocks.registerBlockType('tidesight/popular', {
    edit: ({ attributes: a, setAttributes: set }) => h(Fragment, {},
      h(InspectorControls, {}, h(PanelBody, { title: __('Popular posts', 'tidesight') },
        h(RangeControl, { label: __('How many', 'tidesight'), min: 1, max: 20, value: a.count, onChange: (count) => set({ count }) }),
        h(ToggleControl, { label: __('Show the number of views', 'tidesight'), checked: a.views, onChange: (views) => set({ views }) }),
        h(Types, { value: a.type, onChange: (type) => set({ type }) }))),
      h('div', useBlockProps(), h(wp.serverSideRender, { block: 'tidesight/popular', attributes: a,
        EmptyResponsePlaceholder: () => h('p', {}, __('The most read posts appear here once visits have come.', 'tidesight')) }))),
    save: () => null
  });
})(window.wp);
