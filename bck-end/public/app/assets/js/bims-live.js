/* =========================================================
   bims-live.js — connection between the pages and the BIMS server
   ---------------------------------------------------------
   Loaded BEFORE data.js.

   Staff pages: loads the residents and the shared working records, and saves
   changes to them (BIMS.api.shared). Without a valid server session the page
   returns to sign-in; it never falls back to sample data, because work done on
   samples would be lost.

   Public pages: loads only the public settings. Registrations are sent with
   BIMS.api.submitRegistration and tracked on the server.

   Requests are synchronous because every page script reads BIMS.data while the
   page is still being parsed.
   ========================================================= */
(function () {
  "use strict";

  const win = window;
  const isLoginPage = /login\.html$/.test(location.pathname);
  const signedIn = sessionStorage.getItem("bims-staff");
  // The public forms always work as a visitor's, even in a tab where staff are signed in.
  const isPublicForm = /(register|request-document)\.html$/.test(location.pathname);
  const staffMode = Boolean(signedIn) && !isLoginPage && !isPublicForm;

  function apiRequest(method, url, body) {
    const xhr = new XMLHttpRequest();
    try {
      xhr.open(method, url, false);
      xhr.setRequestHeader("Accept", "application/json");
      if (body !== undefined) xhr.setRequestHeader("Content-Type", "application/json");
      const csrf = sessionStorage.getItem("bims-csrf");
      if (csrf && method !== "GET") xhr.setRequestHeader("X-CSRF-Token", csrf);
      xhr.send(body === undefined ? null : JSON.stringify(body));
    } catch {
      throw Object.assign(Error("Cannot reach the BIMS server. Check the connection and try again."), { status: 0 });
    }
    let parsed = null;
    try { parsed = JSON.parse(xhr.responseText); } catch { /* Not an API reply. */ }
    if (xhr.status >= 200 && xhr.status < 300 && parsed?.ok) return parsed.data;
    throw Object.assign(Error(parsed?.error?.message || "The server could not complete the request."), { status: xhr.status });
  }
  function fileContent(url) {
    const xhr = new XMLHttpRequest();
    xhr.open("GET", url, false);
    xhr.overrideMimeType("text/plain; charset=x-user-defined");
    xhr.send(null);
    if (xhr.status !== 200) throw Error("The file could not be opened.");
    return btoa(Array.from(xhr.responseText, (c) => String.fromCharCode(c.charCodeAt(0) & 0xff)).join(""));
  }
  function forgetSession() {
    sessionStorage.removeItem("bims-csrf");
    sessionStorage.removeItem("bims-staff");
    for (const key of Object.keys(sessionStorage)) if (key.startsWith("bims-staff-test-session")) sessionStorage.removeItem(key);
  }
  function returnToSignIn(reason) {
    forgetSession();
    const next = location.pathname.split("/").pop() + location.search + location.hash;
    location.replace("login.html?" + new URLSearchParams({ reason, next }));
  }

  // Page field => database column, with the value the database expects.
  function normalizeSex(value) {
    return { male: "male", female: "female", intersex: "other" }[String(value || "").toLowerCase()] || null;
  }
  const requestUrl = (reference, action) => "/api/public/requests/" + encodeURIComponent(reference) + (action ? "/" + action : "");

  win.BIMS = win.BIMS || {};
  win.BIMS.api = {
    // End the server session too; closing the page alone leaves it usable.
    signOut() {
      try {
        if (sessionStorage.getItem("bims-csrf")) apiRequest("POST", "/api/auth/logout", {});
      } catch (error) {
        console.warn("[BIMS] Server sign-out failed; the session will expire by itself.", error);
      }
      forgetSession();
    },
    staffAccount() {
      try { return JSON.parse(sessionStorage.getItem("bims-staff")); } catch { return null; }
    },
    staffPermissions() { return this.staffAccount()?.permissions || []; },

    listBlotter: () => apiRequest("GET", "/api/blotter"),
    createBlotter: (body) => apiRequest("POST", "/api/blotter", body),
    getBlotter: (id) => apiRequest("GET", "/api/blotter/" + id),
    actOnBlotter: (id, body) => apiRequest("POST", "/api/blotter/" + id + "/actions", body),
    attachToBlotter: (id, body) => apiRequest("POST", "/api/blotter/" + id + "/files", body),
    blotterFileUrl: (id, file) => "/api/blotter/" + id + "/files/" + file,
    logBlotterPrint: (id) => apiRequest("POST", "/api/blotter/" + id + "/print", {}),

    previewImportUndo: (batch) => apiRequest("GET", "/api/imports/" + encodeURIComponent(batch) + "/undo"),
    undoImport: (batch, body) => apiRequest("POST", "/api/imports/" + encodeURIComponent(batch) + "/undo", body),

    listAudit: (filters) => apiRequest("GET", "/api/audit?" + new URLSearchParams(Object.entries(filters).filter(([, value]) => value !== ""))),
    verifyAudit: () => apiRequest("GET", "/api/audit/verify"),
    systemStatus: () => apiRequest("GET", "/api/system/status"),
    listBackups: () => apiRequest("GET", "/api/backups"),
    setBackupSchedule: (hours) => apiRequest("POST", "/api/backups/schedule", { hours }),
    backUpNow() { return this.slowRequest("/api/backups", {}); },
    restoreBackup(body) { return this.slowRequest("/api/backups/restore", body); },
    // Not synchronous like the others: this takes a while, and the page must show that.
    async slowRequest(url, body) {
      const reply = await fetch(url, { method: "POST", credentials: "same-origin", body: JSON.stringify(body),
        headers: { "Content-Type": "application/json", "Accept": "application/json", "X-CSRF-Token": sessionStorage.getItem("bims-csrf") || "" } });
      const parsed = await reply.json().catch(() => null);
      if (reply.ok && parsed?.ok) return parsed.data;
      throw Error(parsed?.error?.message || "The server did not answer. Wait a few minutes, sign in again and check the records before retrying.");
    },

    listStaff: () => apiRequest("GET", "/api/staff"),
    createStaff: (body) => apiRequest("POST", "/api/staff", body),
    updateStaff: (id, body) => apiRequest("POST", "/api/staff/" + id, body),
    resetStaffPassword: (id) => apiRequest("POST", "/api/staff/" + id + "/password", {}),
    resetStaffTwoStep: (id) => apiRequest("POST", "/api/staff/" + id + "/two-step-reset", {}),
    signedInAs: () => apiRequest("GET", "/api/auth/me"),
    newBackupCodes: (password) => apiRequest("POST", "/api/auth/two-step/codes", { password }),
    changePassword: (current, next) => apiRequest("POST", "/api/auth/password", { current_password: current, new_password: next }),

    // Stored files as base64, the form the pages use.
    evidenceContent: (id, download) => fileContent("/api/evidence/" + encodeURIComponent(id) + "/file" + (download ? "?download=1" : "")),
    submissionFile: (requestId, documentId, download) => fileContent("/api/submissions/" + encodeURIComponent(requestId) +
      "/files/" + encodeURIComponent(documentId) + (download ? "?download=1" : "")),
    // ---- Requests sent and tracked by residents ----
    submitDocument: (document, pin) => apiRequest("POST", "/api/public/documents", { document, pin }),
    reviseDocument: (reference, values, revision) => apiRequest("POST", requestUrl(reference, "revise"), { values, revision }),
    submitRegistration: (visit, requests, pin) => apiRequest("POST", "/api/public/registrations", { visit, requests, pin }),
    /** Status summary, or null when it cannot be shown. */
    requestStatus(reference) {
      try { return apiRequest("GET", requestUrl(reference)); } catch (error) {
        if (error.status !== 404) console.warn("[BIMS] Could not read the request status.", error);
        return null;
      }
    },
    /** 'private', 'limited' or 'denied'. */
    verifyRequest(reference, pin) {
      try { apiRequest("POST", requestUrl(reference, "verify"), { pin }); return "private"; } catch (error) {
        if (error.status === 429) return "limited";
        if (error.status === 401 || error.status === 404) return "denied";
        throw error;
      }
    },
    privateRequest(reference) {
      try { return apiRequest("GET", requestUrl(reference, "private")); } catch (error) {
        if (error.status === 401) return null;
        throw error;
      }
    },
    reviseRegistration: (reference, requestId, values, clears) =>
      apiRequest("POST", requestUrl(reference, "revise"), { request_id: requestId, values, clears }),
    leaveRequest() {
      try { apiRequest("DELETE", "/api/public/requests/private"); } catch { /* Expires by itself. */ }
    },
  };

  if (isLoginPage) return;
  if (!staffMode) {
    try { win.BIMS.api.publicSettings = apiRequest("GET", "/api/public/settings"); } catch (error) {
      console.warn("[BIMS] Public settings are unavailable.", error);
    }
    return;
  }

  /* ---------- Shared staff data ---------- */
  // How each collection is stored; matches SharedState::COLLECTIONS on the server.
  const KINDS = {
    requests: "list", visits: "list", batches: "list", occupancies: "list", censusYears: "list",
    requestAccess: "map", records: "map", aliases: "map", households: "map", families: "map", dwellings: "map",
    businesses: "map", lifeEvents: "map", documents: "map", documentConfigurations: "map", users: "map",
    identityMerges: "append", membershipHistory: "append", censusLedger: "append", audit: "append",
  };
  const clone = (value) => JSON.parse(JSON.stringify(value));
  const listKey = (name, item) => String(name === "censusYears" ? item.year : item.id);

  /**
   * A copy of the data that copies a collection only when it is first used. Most
   * actions use a few of them, and all together they can be many megabytes.
   * used: the collections that were read or replaced.
   */
  function lazyCopy(source, defaults) {
    const copy = {}, used = new Set();
    for (const name of new Set([...Object.keys(defaults), ...Object.keys(source)])) {
      let value;
      Object.defineProperty(copy, name, {
        enumerable: true, configurable: true,
        get() {
          if (!used.has(name)) {
            used.add(name);
            value = Object.hasOwn(source, name) ? clone(source[name]) : defaults[name];
          }
          return value;
        },
        set(replacement) { used.add(name); value = replacement; },
      });
    }
    return { copy, used };
  }

  /** The items that differ between two versions of the data. */
  function changesBetween(before, after, saved) {
    const changes = [];
    for (const [c, kind] of Object.entries(KINDS)) {
      const now = after[c], text = JSON.stringify(now);
      if (now === undefined || text === JSON.stringify(before[c])) continue;
      // A collection the server does not hold yet still has its built-in default.
      const old = Object.hasOwn(saved, c) || kind === "append" ? before[c] : kind === "map" ? {} : [];
      if (kind === "map") {
        for (const k of Object.keys(old)) if (!Object.hasOwn(now, k)) throw Error("Shared records cannot be deleted.");
        for (const [k, v] of Object.entries(now)) if (JSON.stringify(v) !== JSON.stringify(old[k])) changes.push({ c, k, v });
        continue;
      }
      if (kind === "append") {
        const at = c === "audit" ? "first" : "last", added = now.length - old.length;
        const kept = at === "first" ? now.slice(added) : now.slice(0, old.length);
        if (added < 0 || JSON.stringify(kept) !== JSON.stringify(old)) throw Error("Recorded history cannot be changed.");
        const items = at === "first" ? now.slice(0, added).reverse() : now.slice(old.length);
        for (const v of items) changes.push({ c, v, at });
        continue;
      }
      const known = new Map(old.map((item) => [listKey(c, item), JSON.stringify(item)]));
      const first = [];
      let seen = 0;
      for (const v of now) {
        const k = listKey(c, v);
        if (known.has(k)) {
          seen++;
          if (known.get(k) !== JSON.stringify(v)) changes.push({ c, k, v });
        } else if (seen) changes.push({ c, k, v, at: "last" });
        else first.push({ c, k, v, at: "first" });
      }
      if (seen !== known.size) throw Error("Shared records cannot be deleted.");
      changes.push(...first.reverse());
    }
    return changes;
  }

  const shared = {
    state: {},
    revision: 0,
    /** Get the newest data. Returns the staff list when anything was loaded. */
    refresh(force = false) {
      const data = apiRequest("GET", "/api/shared/state" + (force ? "" : "?since=" + this.revision));
      if (data.unchanged) return null;
      this.state = data.state;
      this.revision = data.revision;
      return data.staff;
    },
    /** A copy the caller may change freely. */
    read(normalize) { return lazyCopy(this.state, normalize({})).copy; },
    /**
     * Run a change on the newest data and save it. When someone else saves
     * first, the change runs again on their result, so its own checks decide
     * whether it still applies.
     */
    commit(change, normalize) {
      try {
        for (let attempt = 0; attempt < 6; attempt++) {
          this.refresh();
          const source = this.state, { copy: next, used } = lazyCopy(source, normalize({}));
          const before = { ...normalize({}), ...source }, after = {};
          const result = change(next, { used, before });
          // What was never read cannot have changed.
          for (const name of used) if (next[name] !== undefined) after[name] = clone(next[name]);
          const changes = changesBetween(before, after, source);
          if (!changes.length) return result;
          let reply;
          try {
            reply = apiRequest("POST", "/api/shared/changes", { base_revision: this.revision, changes });
          } catch (error) {
            if (error.status === 409) continue;
            throw error;
          }
          this.revision = reply.revision;
          this.state = { ...source };
          for (const { c } of changes) this.state[c] = after[c];
          // Some items are completed by the server, such as new document requests.
          for (const [name, items] of Object.entries(reply.saved)) Object.assign(this.state[name], items);
          return result;
        }
      } catch (error) {
        if (error.status === 401) {
          returnToSignIn("expired");
          throw Error("Your session has ended. Sign in again; this change was not saved.");
        }
        throw error;
      }
      throw Error("Other staff are saving at the same time. This change was not saved; try again.");
    },
  };

  function ageFrom(dob) {
    const born = dob ? new Date(dob + "T00:00:00") : null;
    if (!born || isNaN(born)) return "";
    const now = new Date(), age = now.getFullYear() - born.getFullYear();
    return now < new Date(now.getFullYear(), born.getMonth(), born.getDate()) ? age - 1 : age;
  }
  function statusLabel(row) {
    if (row.record_status === "transferred") return "Transferred";
    if (row.record_status === "deceased") return "Deceased";
    return row.verification_status === "verified" ? "Verified" : "Pending Verification";
  }
  const SEX_LABEL = { male: "Male", female: "Female", other: "Intersex" };
  const titleCase = (value) => value ? value.charAt(0).toUpperCase() + value.slice(1) : "";

  function loadResidents() {
    const rows = [];
    for (let page = 1; ; page++) {
      const batch = apiRequest("GET", "/api/residents?per_page=10000&page=" + page);
      rows.push(...batch.data);
      if (!batch.data.length || rows.length >= batch.total) return rows;
    }
  }
  // Details beyond these columns come from the shared resident records.
  function residentFromRow(row) {
    const age = ageFrom(row.birth_date);
    return {
      id: row.resident_ref,
      backendId: row.resident_id,
      barangay: win.BIMS_CONFIG.barangay.name,
      first: row.first_name || "",
      middle: row.middle_name || "",
      last: row.last_name || "",
      suffix: row.name_suffix || "",
      dob: row.birth_date || "",
      age,
      pob: row.birth_place || "",
      citizenship: row.citizenship || "",
      sex: SEX_LABEL[row.sex] || "",
      civil: titleCase(row.civil_status),
      purok: row.purok_code || "",
      street: row.street || "",
      house: row.house_no || "",
      household: "",
      relation: "",
      contact: row.mobile_number || "",
      email: row.email || "",
      education: "",
      employment: "",
      occupation: "",
      // Not recorded in this table; the pages read any text here as "yes".
      senior: null,
      pwd: null,
      solo: null,
      pwdClass: "",
      religion: "",
      ip: "",
      tribe: "",
      status: statusLabel(row),
      voter: "",
      voterLoc: "",
      voterVerified: "",
      since: "",
      updated: row.updated_at || row.created_at || "",
    };
  }

  const ROLE = {
    super_admin: ["super", "System Administrator"], system_admin: ["super", "System Administrator"],
    barangay_admin: ["admin", "Barangay Admin"], secretary: ["secretary", "Secretary"],
    official: ["official", "Official"], staff: ["staff", "Staff"],
  };
  win.__BIMS_LIVE_RESIDENTS__ = [];
  win.__BIMS_LIVE_STAFF__ = [];
  try {
    win.__BIMS_LIVE_STAFF__ = (shared.refresh(true) || []).map((person) => {
      const [roleKey, role] = ROLE[person.role_code] || ROLE.staff;
      return {
        id: "STAFF-" + person.staff_id, name: person.full_name, email: person.username, role, roleKey,
        barangay: win.BIMS_CONFIG.barangay.name, status: person.account_status === "active" ? "Active" : "Deactivated",
        mfa: false, last: "Not shown",
      };
    });
    if (win.BIMS.api.staffPermissions().includes("resident.view")) win.__BIMS_LIVE_RESIDENTS__ = loadResidents().map(residentFromRow);
    win.BIMS.api.shared = shared;
  } catch (error) {
    console.error("[BIMS] Could not load the shared data.", error);
    win.BIMS.api.shared = shared;
    returnToSignIn(error.status === 401 ? "expired" : "offline");
  }
})();
