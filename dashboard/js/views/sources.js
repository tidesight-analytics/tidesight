// Acquisition: channels (GA4's default channel group), sources, mediums, campaigns, referrers and their exact URLs,
// source categories, landing pages. A row drills into what is inside it (dims.js drillDim): a channel into its
// sources (Referral into referrers, Direct into landing pages), a source into its referring URLs or campaigns.
import { reportPage } from './report-page.js';

export function render(root, ctx) {
  reportPage(root, ctx, { title: 'Acquisition', tabs: [
    { dim: 'channel', label: 'Channels' }, { dim: 'source', label: 'Sources' }, { dim: 'medium', label: 'Mediums' },
    { dim: 'campaign', label: 'Campaigns' }, { dim: 'term', label: 'Terms' }, { dim: 'content', label: 'Ad content' },
    { dim: 'referrer', label: 'Referrers' }, { dim: 'referrer_url', label: 'Referrer URLs' }, { dim: 'category', label: 'Categories' },
    { dim: 'entry', label: 'Landing pages' }],
  emptyHint: 'No visits in this period. Campaigns come from utm_ parameters in the landing URL.' });
}
