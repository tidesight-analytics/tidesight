// A published post's statistics in the block editor's sidebar. (The classic editor has a box: Panels::box().)
((wp) => {
  'use strict';
  const { createElement: h, useEffect, useRef } = wp.element, Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || (wp.editPost && wp.editPost.PluginDocumentSettingPanel);
  if (!Panel) return;
  const Stats = ({ path }) => {
    const box = useRef(null);
    useEffect(() => { if (box.current) window.tidesightPanel(box.current); }, []);
    return h('div', { ref: box, 'data-tidesight': 'page', 'data-path': path });
  };
  wp.plugins.registerPlugin('tidesight', {
    icon: null,
    render: () => {
      const path = wp.data.useSelect((select) => {
        const post = select('core/editor').getCurrentPost();
        try { return post && post.status === 'publish' && post.link ? new URL(post.link).pathname : ''; } catch (e) { return ''; }
      }, []);
      return path ? h(Panel, { name: 'tidesight', title: window.tidesightAccess.text.title }, h(Stats, { path, key: path })) : null;
    }
  });
})(window.wp);
