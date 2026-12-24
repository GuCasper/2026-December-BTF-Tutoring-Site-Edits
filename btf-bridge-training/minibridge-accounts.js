/* Shared by the live tables, player profile and replay dialog. */
function openBridgeAccount(api, user, password, legacy = null) {
  if (document.getElementById('btf-signup')) return;
  const dialog = document.createElement('dialog');
  dialog.id = 'btf-signup';
  dialog.setAttribute('aria-labelledby', 'btf-title');
  dialog.innerHTML = `
    <style>
      #btf-signup{box-sizing:border-box;width:min(440px,94vw);max-height:92dvh;overflow:auto;border:0;border-radius:18px;padding:clamp(18px,4vw,28px);color:#071a3c;background:white;font:16px/1.45 system-ui,sans-serif}
      #btf-signup::backdrop{background:rgba(4,18,38,.85)}
      #btf-signup h2{font:bold 1.85rem Georgia,serif;margin:0}
      #btf-signup p{font-size:.9rem;margin:10px 0;color:#475d55}
      #btf-signup label{display:block;margin:12px 0 4px;font-weight:700;font-size:.9rem}
      #btf-signup input,#btf-signup button{box-sizing:border-box;width:100%;padding:11px;border:1px solid #aebdb6;border-radius:8px;font:inherit;color:inherit;background:white}
      #btf-signup button{margin-top:10px;font-weight:700;cursor:pointer}
      #btf-signup button[type=submit]{background:#ffc915;border-color:#cc9600}
      #btf-signup [hidden]{display:none!important}
      #btf-signup [role=alert]{color:#982636}
      #btf-signup button:disabled{opacity:.55;cursor:wait}
    </style>
    <h2 id="btf-title"></h2>
    <form id="btf-details">
      <p id="btf-info"></p>
      <label for="btf-user">Username</label>
      <input id="btf-user" maxlength="20" required autocomplete="username" aria-describedby="btf-hint">
      <p id="btf-hint">Use 3–20 letters, numbers, hyphens or underscores. Other players will see this name. Avoid your real name.</p>
      <div id="btf-admin" hidden>
        <label for="btf-key">Private setup key from ADMIN-SETUP.txt</label>
        <input id="btf-key" type="password" autocomplete="off" required disabled>
      </div>
      <div id="btf-new">
        <label for="btf-pass">Password (at least 10 characters)</label>
        <input id="btf-pass" type="password" required minlength="10" maxlength="72" autocomplete="new-password">
      </div>
      <button type="submit" id="btf-submit">Create account &amp; log in</button>
    </form>
    <p role="alert" id="btf-status"></p>
    <button type="button" id="btf-back">Back to login</button>`;
  document.body.append(dialog);
  const field = id => dialog.querySelector('#btf-' + id);
  const name = field('user'), pass = field('pass'), key = field('key');
  const admin = !!legacy?.admin_setup, keepPassword = !!legacy && !admin;
  const previous = user.value, originalPassword = legacy ? password.value : '';
  name.value = legacy ? legacy.username : '';
  name.readOnly = admin;
  field('hint').hidden = admin;
  field('admin').hidden = key.disabled = !admin;
  field('new').hidden = pass.disabled = keepPassword;
  field('title').textContent = admin ? 'Secure Admin' : legacy ? 'Choose your username' : 'Create account';
  field('info').textContent = admin ? 'Replace the original administrator password once.' :
    legacy ? 'Keep your old code or pick a new username. Your password and boards stay the same.' :
    'Already have a player code? Go back and log in with it to keep your boards.';
  if (legacy) field('submit').textContent = 'Save & log in';
  if (admin) {
    pass.minLength = 12;
    field('new').querySelector('label').textContent = 'New administrator password (12+ characters)';
  }
  let busy = false;
  field('details').onsubmit = async event => {
    event.preventDefault();
    if (busy) return;
    busy = true;
    const nextPassword = keepPassword ? originalPassword : pass.value;
    const fields = {username:name.value.trim(), password:legacy ? originalPassword : nextPassword};
    if (legacy) fields.previous = previous;
    if (admin) Object.assign(fields, {setup_key:key.value, new_password:nextPassword});
    field('status').textContent = '';
    const controls = dialog.querySelectorAll('button,input:enabled');
    controls.forEach(c => c.disabled = true);
    try {
      const data = await api(legacy ? 'setup' : 'signup', fields);
      if (!data.username) throw new Error('Refresh the page and try logging in.');
      user.value = data.username;
      password.value = nextPassword;
      dialog.close();
      user.form.requestSubmit();
    } catch (error) {
      field('status').textContent = error.message;
    } finally {
      controls.forEach(c => c.disabled = false);
      busy = false;
    }
  };
  field('back').onclick = () => dialog.close();
  dialog.oncancel = event => { if (busy) event.preventDefault(); };
  dialog.onclose = () => dialog.remove();
  dialog.showModal();
  (admin ? key : name).focus();
}
