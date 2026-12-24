let authConfig = { csrf_token: '', google_enabled: false, google_client_id: '' };

const $ = (id) => document.getElementById(id);
function showMessage(message, type='error'){const box=$('authMessage');box.className='alert '+type;box.textContent=message;}
function hideMessage(){const box=$('authMessage');box.className='alert hidden';box.textContent='';}
function showRegister(){hideMessage();$('formTitle').textContent='Create your account';$('formSubtitle').textContent='Book visits, save nail designs and pay online.';$('loginForm').classList.add('hidden');$('registerForm').classList.remove('hidden');}
function showLogin(){hideMessage();$('formTitle').textContent='Sign in';$('formSubtitle').textContent='Use the email you registered with, or Google.';$('registerForm').classList.add('hidden');$('loginForm').classList.remove('hidden');}
function strongPassword(p){return p.length>=8&&/[A-Z]/.test(p)&&/[a-z]/.test(p)&&/[0-9]/.test(p)&&/[^A-Za-z0-9]/.test(p);}
function withCsrf(fd){fd.append('csrf_token',authConfig.csrf_token);return fd;}
async function jsonPost(url,fd){const r=await fetch(url,{method:'POST',body:fd,headers:{'Accept':'application/json'}});let data;try{data=await r.json();}catch{throw new Error('The server returned an invalid response.');}return data;}

async function loadConfig(){
  const r=await fetch('backend/public-config.php',{headers:{Accept:'application/json'}});
  authConfig=await r.json();
  if(!authConfig.google_enabled){
    $('googleDisabledLogin').classList.remove('hidden');
    $('googleDisabledRegister').classList.remove('hidden');
    $('googleButton').classList.add('hidden');
    $('googleRegisterButton').classList.add('hidden');
  }
  initializeGoogle();
}


// Only one sign-in request may be in flight. A second click would reach the server with the
// pre-login session after the first one rotated it, fail CSRF (419), and overwrite the new
// login cookie, which then logs the user out on their next click.
let signingIn=false;
function setSigningIn(on){signingIn=on;const b=$('loginButton');if(!b)return;if(on){b.dataset.label=b.dataset.label||b.textContent;b.textContent='Signing in...';}else if(b.dataset.label){b.textContent=b.dataset.label;}b.disabled=on;}
async function userLogin(){if(signingIn)return;hideMessage();const id=$('loginIdentifier').value.trim(),pw=$('loginPassword').value;if(!id||!pw)return showMessage('Enter your email and password.');const fd=withCsrf(new FormData());fd.append('identifier',id);fd.append('password',pw);setSigningIn(true);try{const d=await jsonPost('backend/user-login.php',fd);if(d.status==='success'){location.href=d.redirect;return;}showMessage(d.message);}catch(e){showMessage(e.message);}setSigningIn(false);}
async function registerUser(){
  hideMessage();
  const first=$('registerFirstName').value.trim();
  const middle=$('registerMiddleName').value.trim();
  const last=$('registerLastName').value.trim();
  const email=$('registerEmail').value.trim();
  const phone=$('registerPhone').value.trim();
  const pw=$('registerPassword').value;
  const cp=$('registerConfirmPassword').value;
  if(!first||!last||!email||!phone||!pw||!cp)return showMessage('Complete all required fields.');
  const namePattern=/^[\p{L}\p{M}]+(?:[ '.\-]{1,2}[\p{L}\p{M}]+)*\.?$/u;
  if(!namePattern.test(first)||!namePattern.test(last)||(middle&&!namePattern.test(middle)))return showMessage('Names may contain letters, spaces, periods, apostrophes and hyphens only.');
  const phoneProblem=omgPhoneProblem(phone);
  if(phoneProblem){$('registerPhone').focus();return showMessage('Mobile number: '+phoneProblem);}
  if(!strongPassword(pw))return showMessage('Password does not meet the security rules.');
  if(pw!==cp)return showMessage('Passwords do not match.');
  if(!$('registerAllergies').value.trim()){$('registerAllergies').focus();return showMessage('Tell us about any allergies. Enter N/A if you have none.');}
  if(!$('registerConsent').checked)return showMessage('Please confirm the privacy/account terms.');
  const fd=withCsrf(new FormData());
  [['first_name',first],['middle_name',middle],['last_name',last],['name_suffix',$('registerSuffix').value],['email',email],['phone_number',phone],['password',pw],['confirm_password',cp],['date_of_birth',$('registerDob').value],['nail_preferences',$('registerNailPreferences').value.trim()],['allergy_notes',$('registerAllergies').value.trim()]].forEach(([k,v])=>fd.append(k,v));
  try {
    const d = await jsonPost('backend/register.php',fd);
    if (d.status === 'success') {
      showRegisteredDialog(email);
    } else if (d.message && d.message.includes('An account already exists')) {
      showMessage(d.message + ' If you registered before but have not verified your email, use Resend verification email below. Use the email address from that account.');
    } else {
      showMessage(d.message);
    }
  } catch (e) { showMessage(e.message); }
}

async function resendRegistrationEmail(){
  hideMessage();
  const email = $('registerEmail').value.trim();
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
    return showMessage('Enter your registered email address above before resending.');
  }
  const button = $('resendRegisterVerification');
  button.disabled = true;
  const originalLabel = button.textContent;
  button.textContent = 'Sending...';
  try {
    const fd = withCsrf(new FormData());
    fd.append('email', email);
    const d = await jsonPost('backend/resend-verification.php', fd);
    showMessage(d.message, d.status === 'success' ? 'success' : 'error');
  } catch (e) {
    showMessage(e.message);
  } finally {
    button.disabled = false;
    button.textContent = originalLabel;
  }
}

function installRegistrationInputGuards(){
  const sanitizeName=value=>value.replace(/[^\p{L}\p{M} '.\-]/gu,'');
  ['registerFirstName','registerMiddleName','registerLastName'].forEach(id=>{
    const el=$(id);
    el.addEventListener('input',()=>{
      const before=el.value.slice(0,el.selectionStart ?? el.value.length);
      const result=sanitizeName(el.value);
      if(result!==el.value){
        el.value=result;
        const pos=sanitizeName(before).length;
        el.setSelectionRange(pos,pos);
      }
    });
  });
}

function installPasswordEyeButtons(){
  document.querySelectorAll('[data-toggle-password]').forEach(button=>{
    const input=$(button.dataset.togglePassword);
    if(!input)return;
    button.addEventListener('click',()=>{
      const show=input.type==='password';
      input.type=show?'text':'password';
      button.setAttribute('aria-label',show?'Hide password':'Show password');
      button.setAttribute('aria-pressed',String(show));
    });
  });
}

function initializeGoogle(){
  if(!authConfig.google_enabled)return;
  if(typeof google==='undefined'||!google.accounts){setTimeout(initializeGoogle,300);return;}
  google.accounts.id.initialize({client_id:authConfig.google_client_id,callback:handleGoogle,auto_select:false,cancel_on_tap_outside:true});
  [['googleButton','continue_with'],['googleRegisterButton','signup_with']].forEach(([id,text])=>{
    const el=$(id); if(!el)return; el.innerHTML='';
    google.accounts.id.renderButton(el,{theme:'outline',size:'large',text,shape:'rectangular',logo_alignment:'left',width:360});
  });
}
async function handleGoogle(response){
  if(!response||!response.credential)return showMessage('Google did not return a sign-in credential.');
  const fd=withCsrf(new FormData());fd.append('credential',response.credential);
  if(signingIn)return;setSigningIn(true);
  try{const d=await jsonPost('backend/google-auth.php',fd);if(d.status==='success'){location.href=d.redirect;return;}showMessage(d.message);}catch(e){showMessage(e.message);}
  setSigningIn(false);
}

document.addEventListener('DOMContentLoaded',()=>{
  $('showRegisterBtn').addEventListener('click',showRegister);
  $('showLoginBtn').addEventListener('click',showLogin);
  $('loginButton').addEventListener('click',userLogin);
  $('registerButton').addEventListener('click',registerUser);
  $('resendRegisterVerification').addEventListener('click',resendRegistrationEmail);
  installRegistrationInputGuards();
  installPasswordEyeButtons();
  const params=new URLSearchParams(location.search);if(params.get('verified')==='1')showMessage('Email verified. You can sign in now.','success');
  if(location.hash==='#register')showRegister();
  loadConfig().catch(()=>showMessage('Some sign-in options could not be loaded.'));
});


/* Centered pop-up right after registration: account created, open the verification link, then sign in. */
function showRegisteredDialog(email){
  let d=document.getElementById('registeredDialog');
  if(!d){
    d=document.createElement('dialog');d.id='registeredDialog';d.className='salon-signout-dialog registered-dialog';
    d.setAttribute('aria-labelledby','registeredTitle');
    d.innerHTML='<div class="signout-content"><div class="signout-icon registered-icon" aria-hidden="true">\u2713</div>'
      +'<h2 id="registeredTitle">Your account has been created</h2>'
      +'<p>We sent a verification link to <strong data-email></strong>.</p>'
      +'<ol class="registered-steps"><li>Open the email from Oh My Gracious (check <strong>Spam</strong> or <strong>Promotions</strong> too).</li><li>Tap <strong>Verify my email</strong>.</li><li>Come back here and sign in.</li></ol>'
      +'<p class="field-help">You can\u2019t sign in until your email is verified. The link works for 1 hour.</p>'
      +'<div class="button-row"><button type="button" class="btn primary" data-ok>OK, go to sign in</button></div></div>';
    document.body.append(d);
    d.querySelector('[data-ok]').addEventListener('click',()=>d.close());
    d.addEventListener('close',()=>{showLogin();const li=$('loginIdentifier');if(li){li.value=d.dataset.email||'';}
      showMessage('Verify your email first, then sign in. Didn\u2019t get it? Use Resend verification email below.','success');});
  }
  d.dataset.email=email;d.querySelector('[data-email]').textContent=email;
  if(typeof d.showModal==='function'){d.showModal();d.querySelector('[data-ok]').focus();}
  else{alert('Your account has been created. Open the verification link sent to '+email+' before signing in.');d.dispatchEvent(new Event('close'));}
}
