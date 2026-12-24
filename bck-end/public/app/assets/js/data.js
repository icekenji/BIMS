/* The lists and helpers every page works on. Staff pages start from the residents and
   accounts loaded by bims-live.js, and resident-workflow.js adds the shared records.
   Public pages have no records at all, only the barangay's own details. */
window.BIMS = window.BIMS || {};
(function () {
  const pad = (n, l = 4) => String(n).padStart(l, "0");
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1, 2)}-${pad(d.getDate(), 2)}`;
  const fullName = (r) => [r?.first, r?.middle, r?.last, r?.suffix].filter(Boolean).join(" ") || "Unnamed resident";

  const CONFIG = window.BIMS_CONFIG || {};
  const PROFILE = CONFIG.barangay || {};
  const PUROKS = Array.isArray(CONFIG.puroks) ? [...CONFIG.puroks] : [];
  const BARANGAY = {
    name: PROFILE.name || "Barangay Name Not Set",
    code: PROFILE.code || "BRGY",
    city: PROFILE.city || "",
    province: PROFILE.province || "",
    region: PROFILE.region || "",
    zipCode: PROFILE.zipCode || "",
    captain: PROFILE.captain || "",
    secretary: PROFILE.secretary || "",
    hallAddress: PROFILE.hallAddress || "",
    officeHours: Array.isArray(PROFILE.officeHours) ? [...PROFILE.officeHours] : [],
    hotline: PROFILE.hotline || "",
    emergencyContact: PROFILE.emergencyContact || "",
    puroks: PUROKS.length,
  };

  const residents = [...(window.__BIMS_LIVE_RESIDENTS__ || [])];
  const byId = Object.fromEntries(residents.map((r) => [r.id, r]));

  const TRIBES = ["Ata-Manobo", "Mandaya", "Dibabawon", "Mansaka", "Kagan"];
  const businessCategories = ["Sari-sari Store", "Food Business", "Restaurant / Eatery", "Retail", "Transportation", "Online Business",
    "Personal Services", "Repair Services", "Agriculture-Related Business"];

  // The built-in document types. Fees and requirements in use come from the document
  // configurations on the server; see doc-flow.js.
  const DOC_TYPES = [
    { name: "Barangay Clearance", fee: 50 },
    { name: "Certificate of Residency", fee: 30 },
    { name: "Certificate of Indigency", fee: 0 },
    { name: "Barangay Business Clearance", fee: 300 },
    { name: "Certificate of Good Moral Character", fee: 50 },
  ];
  const DOC_FLOW = ["Submitted", "Under Review", "Approved", "Preparing Document", "Ready for Pickup", "Released"];
  const DOC_STATUSES = [...DOC_FLOW, "Needs Correction", "Rejected", "Cancelled"];
  // Pickup details come from config.js; unconfirmed office details stay generic.
  const PICKUP = {
    location: BARANGAY.hallAddress || "Barangay Hall front desk",
    hours: BARANGAY.officeHours.length ? BARANGAY.officeHours.join("; ") : "During barangay office hours (please confirm with the barangay office)",
  };

  BIMS.data = {
    // One barangay per installation; the list form is kept for the page modules.
    BARANGAY, BARANGAYS: [BARANGAY], PUROKS, TRIBES, businessCategories, DOC_TYPES, DOC_FLOW, DOC_STATUSES, PICKUP,
    residents, users: [...(window.__BIMS_LIVE_STAFF__ || [])],
    households: [], properties: [], rentals: [], businesses: [], farmers: [], census: [], lifeEvents: [], documents: [], audit: [], notifications: [],
  };
  BIMS.util = Object.assign(BIMS.util || {}, { fullName, byId, today, iso });
})();
