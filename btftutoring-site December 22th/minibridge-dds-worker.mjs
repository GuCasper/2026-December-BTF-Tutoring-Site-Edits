import {Dds, loadDds} from './vendor/bridge-dds/api.js';
import {analyzeDeal} from './minibridge-dds-analysis.mjs';

let ddsPromise;
self.onmessage = async event => {
  const input = event.data;
  try {
    ddsPromise ??= loadDds().then(module => new Dds(module));
    const dds = await ddsPromise;
    const analysis = analyzeDeal(dds, input);
    self.postMessage({request_id: input.request_id, analysis});
    if (input.review) {
      let report = null;
      try {
        const {highlights} = await import('./minibridge-dds-highlights.mjs?v=review4');
        const {declarer, strain} = input.review;
        report = highlights(dds, input.hands, input.review, analysis.tricks[declarer][strain]);
      } catch { /* A missing play record must not hide the original DDS table. */ }
      self.postMessage({request_id: input.request_id, report});
    }
  } catch (error) {
    self.postMessage({request_id: input?.request_id, error: error instanceof Error ? error.message : 'DDS analysis failed'});
  }
};
