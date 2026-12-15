/**
 * Storage for sites, touches and leads.
 *
 * Firestore layout:
 *   sites/{site_key}                    site config (see README, "Site config")
 *   sites/{site_key}/touches/{touch_id} one doc per touch; a duplicate
 *                                       touch_id is ignored, first write wins
 *                                       (the plugin's INSERT IGNORE)
 *   sites/{site_key}/leads/{lead_id}    one doc per identified form fill;
 *                                       email_sha256 links the visitor IDs
 *                                       one person has filled a form from.
 *                                       params.mc_eid on a touch links a
 *                                       visitor to a Mailchimp address
 *   uploads/{site_key}_{lead_id}        one doc per ad-platform conversion
 *                                       upload: the queue and the log. Top
 *                                       level so pending ones can be read
 *                                       across sites without an extra index.
 *
 * Without GOOGLE_CLOUD_PROJECT the service keeps everything in memory and
 * reads site config from the LEADSTREAM_SITES env var (JSON keyed by site
 * key), so local dev and tests need no credentials.
 */

'use strict';

function byCreatedAt(a, b) {
  return String(a.created_at).localeCompare(String(b.created_at));
}

function sitesFromEnv() {
  try {
    return JSON.parse(process.env.LEADSTREAM_SITES || '{}');
  } catch {
    return {};
  }
}

function memoryStore(sites = sitesFromEnv()) {
  const touches = new Map();
  const leads = new Map();
  const uploads = new Map();
  return {
    async getSite(siteKey) {
      return sites[siteKey] || null;
    },
    async addTouch(siteKey, touch) {
      const key = siteKey + '/' + touch.touch_id;
      if (!touches.has(key)) touches.set(key, touch);
    },
    async touchesFor(siteKey, visitorId) {
      return [...touches.entries()]
        .filter(([key, t]) => key.startsWith(siteKey + '/') && t.visitor_id === visitorId)
        .map(([, t]) => t)
        .sort(byCreatedAt);
    },
    async saveLead(siteKey, lead) {
      leads.set(siteKey + '/' + lead.lead_id, lead);
    },
    async visitorsForEmail(siteKey, emailSha256) {
      return [...leads.entries()]
        .filter(([key, l]) => key.startsWith(siteKey + '/') && l.email_sha256 === emailSha256)
        .map(([, l]) => l.visitor_id);
    },
    async visitorsForMcEid(siteKey, mcEid) {
      return [...touches.entries()]
        .filter(([key, t]) => key.startsWith(siteKey + '/') && t.params && t.params.mc_eid === mcEid)
        .map(([, t]) => t.visitor_id);
    },
    async saveUpload(upload) {
      if (!uploads.has(upload.upload_id)) uploads.set(upload.upload_id, upload);
    },
    async pendingUploads(limit) {
      return [...uploads.values()].filter((u) => u.status === 'pending').slice(0, limit);
    },
    async updateUpload(uploadId, patch) {
      uploads.set(uploadId, { ...uploads.get(uploadId), ...patch });
    },
  };
}

function firestoreStore(db) {
  const site = (siteKey) => db.collection('sites').doc(siteKey);
  return {
    async getSite(siteKey) {
      const snap = await site(siteKey).get();
      return snap.exists ? snap.data() : null;
    },
    async addTouch(siteKey, touch) {
      try {
        await site(siteKey).collection('touches').doc(touch.touch_id).create(touch);
      } catch (err) {
        if (err.code !== 6) throw err; // 6 = ALREADY_EXISTS: a duplicate, first write wins
      }
    },
    async touchesFor(siteKey, visitorId) {
      // Sorted here rather than with orderBy, which would need a composite index.
      const snap = await site(siteKey).collection('touches').where('visitor_id', '==', visitorId).get();
      return snap.docs.map((d) => d.data()).sort(byCreatedAt);
    },
    async saveLead(siteKey, lead) {
      await site(siteKey).collection('leads').doc(lead.lead_id).set(lead);
    },
    async visitorsForEmail(siteKey, emailSha256) {
      const snap = await site(siteKey).collection('leads')
        .where('email_sha256', '==', emailSha256).select('visitor_id').limit(50).get();
      return snap.docs.map((d) => d.data().visitor_id);
    },
    async visitorsForMcEid(siteKey, mcEid) {
      const snap = await site(siteKey).collection('touches')
        .where('params.mc_eid', '==', mcEid).select('visitor_id').limit(50).get();
      return snap.docs.map((d) => d.data().visitor_id);
    },
    async saveUpload(upload) {
      try {
        await db.collection('uploads').doc(upload.upload_id).create(upload);
      } catch (err) {
        if (err.code !== 6) throw err; // already queued; first write wins
      }
    },
    async pendingUploads(limit) {
      const snap = await db.collection('uploads').where('status', '==', 'pending').limit(limit).get();
      return snap.docs.map((d) => d.data());
    },
    async updateUpload(uploadId, patch) {
      await db.collection('uploads').doc(uploadId).update(patch);
    },
  };
}

module.exports = { memoryStore, firestoreStore };
