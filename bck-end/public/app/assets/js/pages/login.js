/* Personnel sign in.
   LIVE: credentials are checked against the BIMS backend (POST /api/auth/login).
   The server decides the account's role (mapped to the workspace role key) and
   issues the session cookie + CSRF token. The client-side test session
   (staff-session.js) is still started so idle timeout, logout and permission
   checks keep working in the workspace pages. Residents don't have accounts:
   they use the public forms. */
(function () {
  const { ui: X, data: D, residentWorkflow: W, staffSession: A } = BIMS;
  // Backend role -> workspace role key (server is the authority).
  const ROLE_MAP = { super_admin: "super", system_admin: "super", barangay_admin: "admin", secretary: "secretary", official: "official", staff: "staff" };
  const params = new URLSearchParams(location.search);
  const messages = {
    required: "Sign in to open the staff workspace.",
    expired: "Your session ended: 30 minutes without activity, or time for a new code. Sign in again to continue.",
    unavailable: "This staff session is no longer available. Sign in again.",
    offline: "The BIMS server could not be reached. Check the connection, then sign in again.",
    logout: "You have been signed out.",
    restored: "The backup was restored. Everyone was signed out; sign in with your present password."
  };
  const notice = Object.hasOwn(messages, params.get("reason")) ? messages[params.get("reason")] : "";
  const next = A.target(params.get("next"));

  document.body.innerHTML = `
  <div class="auth-wrap">
    <aside class="auth-art">
      <a class="brand" href="index.html" style="padding:0;color:#fffaf2">${X.seal()}<span><b>${X.esc("Barangay " + D.BARANGAY.name)}</b><small>Information Management System</small></span></a>
      <div class="hide-m staff-auth-copy">
        <h1>One record for every resident, household and request.</h1>
        <p>For barangay personnel and officials only. What you can see depends on your role.</p>
      </div>
      <div class="staff-auth-waves" aria-hidden="true">${X.waves("auth")}</div>
    </aside>
    <main class="auth-form" style="position:relative"><div class="auth-home"><a class="btn" href="index.html" aria-label="Back to home page">${X.icon("house")}<span>Back to home</span></a></div><div style="position:fixed;top:14px;right:14px;z-index:5;background:var(--panel);border:1px solid var(--line);border-radius:12px;box-shadow:var(--shadow)">${X.themeBtn()}</div>
      <div class="auth-card" id="card"></div>
    </main>
  </div>`;

  const card = document.getElementById("card");
  const ROLE_ICON = { super: "server-cog", admin: "user-cog", secretary: "file-text", staff: "users", official: "badge-check" };
  const ROLE_OPTS = Object.entries(X.ROLES).map(([k, r]) => [k, r.label, ROLE_ICON[k] || "user"]);
  const LABEL = Object.fromEntries(ROLE_OPTS.map(([k, l]) => [k, l]));
  const accountRole = (u) => u.roleKey || ({ Administrator: "admin", Secretary: "secretary", Official: "official" }[u.role] || "staff");
  const findAccount = email => W.censusPersonnel().find(u => u.email?.trim().toLowerCase() === email.toLowerCase());
  let pick = X.store.get("bims-last-role", "");
  if (!LABEL[pick]) pick = "";

  function finishSignIn(role,acct,email) {
    try {
      const current=findAccount(email);
      if(current?.id!==acct?.id||current&&(current.status!=="Active"||accountRole(current)!==role)){
        throw Error("The personnel account changed or is unavailable. Start sign-in again.");
      }
      A.start(role,acct?.id||"",email);
      X.store.set("bims-last-role",role);
      location.replace(next);
    } catch(error) {
      const message=card.querySelector('[role=alert]');
      if(message)message.textContent=error.message;
      else X.toast('Sign-in unavailable',error.message,'err');
    }
  }

  // LIVE sign-in: POST /api/auth/login. On success the server has set the
  // BIMSSID session cookie and returned roles + CSRF token. The workspace
  // role comes from the SERVER's role assignment, not the radio chip.
  async function serverSignIn(username, password, chosenRole) {
    let res, payload;
    try {
      res = await fetch("/api/auth/login", {
        method: "POST",
        headers: { "Content-Type": "application/json", "Accept": "application/json" },
        credentials: "same-origin",
        body: JSON.stringify({ username: username, password: password, role: chosenRole })
      });
      payload = await res.json();
    } catch (e) {
      throw Error("Cannot reach the server. Check that it is running and try again.");
    }
    if (!res.ok || !payload || !payload.ok) {
      const msg = (payload && payload.error && payload.error.message) || "The username, password or role is not correct.";
      if (res.status === 429) throw Error("Too many attempts. Wait a few minutes and try again.");
      if (res.status === 0) throw Error("Cannot reach the sign-in service.");
      throw Error(msg);
    }
    return accept(payload.data);
  }

  // The server says who this is and which step comes next.
  function accept(d) {
    // A chosen role that is not the account's was refused by the server, like a wrong password.
    const serverRole = ROLE_MAP[d.roles && d.roles[0]] || "staff";
    // Stash CSRF for later mutating calls + the live-data bridge.
    try {
      sessionStorage.setItem("bims-csrf", d.csrf);
    } catch (e) { throw Error("Allow this browser to store site data, then sign in again."); }
    if (d.two_step === "code") throw Object.assign(Error("Enter your code."), { step: "code" });
    if (d.must_rotate) throw Object.assign(Error("Choose your own password."), { step: "password" });
    if (d.two_step === "setup") throw Object.assign(Error("Connect your phone."), { step: "setup" });
    try {
      sessionStorage.setItem("bims-staff", JSON.stringify({
        staffId: d.staff_id, username: d.username, fullName: d.full_name,
        roles: d.roles, permissions: d.permissions
      }));
      // Shown on the first page (core.js).
      if (d.used_backup_code || d.backup_codes_left <= 2) sessionStorage.setItem("bims-codes-left", d.backup_codes_left);
    } catch (e) { /* private mode: session still works, CSRF retried per call */ }
    return serverRole;
  }

  function enter(role, username) {
    A.start(role, "", username);
    X.store.set("bims-last-role", role);
    location.replace(next);
  }
  /** Show the step the server asks for. False when the error is not about a step. */
  function goToStep(error, username, password) {
    if (error.step === "code") drawCode(username, password);
    else if (error.step === "password") drawNewPassword(username, password);
    else if (error.step === "setup") drawSetup(username);
    else return false;
    return true;
  }
  async function postStep(action, body) {
    let reply;
    try {
      const res = await fetch("/api/auth/two-step" + action, { method: "POST", credentials: "same-origin", body: JSON.stringify(body),
        headers: { "Content-Type": "application/json", "Accept": "application/json", "X-CSRF-Token": sessionStorage.getItem("bims-csrf") } });
      reply = await res.json();
    } catch (e) { throw Error("Cannot reach the server. Check the connection and try again."); }
    if (!reply.ok) throw Error(reply.error.message);
    return reply.data;
  }
  const codeField = (label, hint) => `<label class="field"><span class="label">${label}</span><input class="input" name="code" required autocomplete="one-time-code" maxlength="12" style="font-size:22px;letter-spacing:.2em"><span class="hint">${hint}</span></label>`;
  const backLink = `<button type="button" class="btn ghost" data-again>Start again</button>`;
  function submitStep(form, work) {
    const message = card.querySelector("#msg"), button = form.querySelector("button.primary");
    card.querySelector("[data-again]")?.addEventListener("click", draw);
    form.onsubmit = async (e) => {
      e.preventDefault();
      message.textContent = "";
      const code = form.elements.code.value.trim();
      if (!code) { message.textContent = "Enter the code."; return; }
      button.disabled = true;
      try { await work(code); } catch (error) { button.disabled = false; message.textContent = error.message; form.elements.code.select(); }
    };
    form.elements.code.focus();
  }

  // The second step on a browser that gave no code in the last hours.
  function drawCode(username, password) {
    card.innerHTML = `
      <div><h2 style="font-size:28px">Enter your code</h2><p class="muted" style="margin-top:6px">Open the authenticator app on your phone and type the 6-digit code for BIMS.</p></div>
      <form id="ts" novalidate style="display:flex;flex-direction:column;gap:16px">
        ${codeField("Code", "No phone with you? Type one of your backup codes instead.")}
        <div id="msg" role="alert"></div>
        <button class="btn primary" style="min-height:48px">${X.icon("log-in")}Continue</button>${backLink}
      </form>
      <p class="small muted" style="text-align:center">Never give this code to anyone, also not to an administrator. Lost your phone and codes? Ask an administrator in person to reset it.</p>`;
    X.paint();
    submitStep(card.querySelector("#ts"), async (code) => {
      const data = await postStep("", { code });
      try { enter(accept(data), username); } catch (error) { if (!goToStep(error, username, password)) throw error; }
    });
  }

  // Once per person: connect an authenticator app.
  async function drawSetup(username) {
    let key;
    try { key = await postStep("/setup", {}); } catch (error) { draw(); card.querySelector("#msg").textContent = error.message; return; }
    card.innerHTML = `
      <div><h2 style="font-size:28px">Connect your phone</h2><p class="muted" style="margin-top:6px">You do this once. After that, BIMS asks for a code about once a day.</p></div>
      <ol style="margin:0;padding-left:20px;display:flex;flex-direction:column;gap:6px"><li>Install Google Authenticator or Microsoft Authenticator on your phone.</li><li>In the app, add an account and scan this picture.</li><li>Type the 6-digit code it shows.</li></ol>
      <div style="width:210px;max-width:100%;margin:0 auto;border-radius:10px;overflow:hidden" id="qr">${key.qr}</div>
      <details><summary>Can't scan it?</summary><p class="small">Choose "enter a setup key" in the app and type: <b style="word-break:break-word">${X.esc(key.secret)}</b></p></details>
      <form id="ts" novalidate style="display:flex;flex-direction:column;gap:16px">
        ${codeField("Code from the app", "It changes every 30 seconds.")}
        <div id="msg" role="alert"></div>
        <button class="btn primary" style="min-height:48px">${X.icon("smartphone")}Connect</button>${backLink}
      </form>`;
    X.paint();
    submitStep(card.querySelector("#ts"), async (code) => {
      const data = await postStep("/confirm", { code });
      drawBackupCodes(accept(data), username, data.backup_codes);
    });
  }

  function drawBackupCodes(role, username, codes) {
    card.innerHTML = `
      <div><h2 style="font-size:28px">Save your backup codes</h2><p class="muted" style="margin-top:6px">If you lose your phone, each of these works once. They are shown only now. Print them or write them down, and keep them locked away, not on this computer.</p></div>
      <div class="notice" style="display:grid;grid-template-columns:1fr 1fr;gap:8px;font-family:monospace;font-size:17px" id="codes">${codes.map((code) => `<span>${X.esc(code)}</span>`).join("")}</div>
      <button type="button" class="btn" id="print-codes">${X.icon("printer")}Print</button>
      <label style="display:flex;gap:10px;align-items:center"><input type="checkbox" id="saved"> I saved these codes</label>
      <button type="button" class="btn primary" id="go-on" style="min-height:48px" disabled>Continue to BIMS</button>`;
    X.paint();
    card.querySelector("#print-codes").onclick = () => window.print();
    card.querySelector("#saved").onchange = (e) => { card.querySelector("#go-on").disabled = !e.target.checked; };
    card.querySelector("#go-on").onclick = () => enter(role, username);
  }

  // First sign-in with a temporary password: the person sets their own.
  function drawNewPassword(username, temporary) {
    card.innerHTML = `
      <div><h2 style="font-size:28px">Choose your password</h2><p class="muted" style="margin-top:6px">You signed in with a temporary password. Set your own to continue.</p></div>
      <form id="np" novalidate style="display:flex;flex-direction:column;gap:16px">
        ${X.fields([{ n: "first", l: "New password", t: "password", req: 1, hint: "At least 12 characters, with upper and lower case letters and a number." },
          { n: "second", l: "Repeat the new password", t: "password", req: 1 }])}
        <div id="msg" role="alert"></div>
        <button class="btn primary" style="min-height:48px">${X.icon("key-round")}Save and continue</button>
      </form>`;
    X.paint();
    const form = card.querySelector("#np"), message = card.querySelector("#msg"), button = form.querySelector("button.primary");
    form.querySelectorAll("input").forEach((input) => { input.autocomplete = "new-password"; });
    form.onsubmit = async (e) => {
      e.preventDefault();
      message.textContent = "";
      if (!X.validate(form)) return;
      const chosen = form.elements.first.value;
      if (chosen !== form.elements.second.value) { message.textContent = "The two passwords don't match."; return; }
      button.disabled = true;
      try {
        const res = await fetch("/api/auth/password", {
          method: "POST",
          headers: { "Content-Type": "application/json", "X-CSRF-Token": sessionStorage.getItem("bims-csrf") },
          body: JSON.stringify({ current_password: temporary, new_password: chosen })
        });
        const payload = await res.json();
        if (!payload.ok) throw Error(payload.error.message);
        enter(await serverSignIn(username, chosen, pick), username);
      } catch (error) {
        if (goToStep(error, username, chosen)) return;
        button.disabled = false;
        message.textContent = error.message;
      }
    };
  }

  const draw = () => {
    card.innerHTML = `
      <div><h2 style="font-size:28px">Sign in</h2><p class="muted" style="margin-top:6px">For barangay personnel and officials.</p></div>
      ${notice ? `<p class="notice">${X.icon("info")}<span>${X.esc(notice)}</span></p>` : ""}
      <form id="lf" novalidate style="display:flex;flex-direction:column;gap:16px">
        <div class="field" role="radiogroup" aria-labelledby="roleLbl"><span class="label" id="roleLbl">Sign in as<span class="req" aria-hidden="true">*</span></span><div class="chips">${ROLE_OPTS.map(([k, l, i]) => `<label class="chip-opt"><input type="radio" name="role" value="${k}"${k === pick ? " checked" : ""}><span>${X.icon(i)}${X.esc(l)}</span></label>`).join("")}</div><span class="hint" id="roleHint"></span><span class="err" id="roleErr">Choose your role.</span></div>
        ${X.fields([{ n: "email", l: "Work email or username", t: "text", req: 1, ph: "name@barangay.gov.ph" }])}
        <div class="field"><label for="pw">Password</label><div style="position:relative"><input class="input" id="pw" name="pw" type="password" required autocomplete="current-password" style="padding-right:48px"><button type="button" class="btn ghost sm icon" id="eye" style="position:absolute;right:4px;top:5px" aria-label="Show password">${X.icon("eye")}</button></div><span class="err">Enter your password.</span></div>
        <div id="msg" role="alert"></div>
        <button class="btn primary" style="min-height:48px">${X.icon("log-in")}Sign in</button>
      </form>
      <p class="small muted" style="text-align:center">Your role is set by an administrator. Forgot your password? Ask them for a new temporary one.</p>
      <div class="notice">${X.icon("info")}<span>Residents don't need to sign in. <a href="request-document.html">Request a document</a>, <a href="register.html">submit resident information</a> or <a href="track-request.html">track a request</a>.</span></div>`;
    X.paint();
    const hint = card.querySelector("#roleHint");
    const showHint = () => { hint.textContent = pick ? `You'll sign in as ${LABEL[pick]}.` : "Choose the role given to your account."; };
    card.querySelectorAll("[name=role]").forEach((r) => r.addEventListener("change", () => { pick = r.value; card.querySelector("#roleErr").closest(".field").classList.remove("invalid"); showHint(); }));
    showHint();
    card.querySelector("#eye").onclick = () => { const p = card.querySelector("#pw"); const show = p.type === "password"; p.type = show ? "text" : "password"; card.querySelector("#eye").setAttribute("aria-label", show ? "Hide password" : "Show password"); };
    card.querySelector("#lf").onsubmit = async (e) => {
      e.preventDefault();
      const roleOk = Boolean(pick);
      card.querySelector("#roleErr").closest(".field").classList.toggle("invalid", !roleOk);
      if (!X.validate(card) || !roleOk) { if (!roleOk) card.querySelector("[name=role]").focus(); return; }
      const username = card.querySelector("[name=email]").value.trim();
      const password = card.querySelector("#pw").value;
      const btn = card.querySelector('button[type=submit], #lf button:not([type=button])');
      if (btn) btn.disabled = true;
      card.querySelector("#msg").textContent = "";
      try {
        // Server accepted. Start the workspace session under the server's role.
        enter(await serverSignIn(username, password, pick), username);
      } catch (err) {
        if (btn) btn.disabled = false;
        if (goToStep(err, username, password)) return;
        card.querySelector("#msg").textContent = String(err.message || err);
      }
    };
  };

  if(A.read().status==='active'&&X.role){
    card.innerHTML='<h2>Personnel session is active</h2><p>Return to the workspace or choose to sign in as a different account.</p>'+
      '<div class="workflow-actions"><a class="btn primary" href="'+X.esc(next)+'">Return to staff workspace</a>'+
      '<button type="button" class="btn" id="switch-account">Use a different account</button></div>';
    card.querySelector('#switch-account').onclick=draw;
    X.paint();
  }else draw();
})();
