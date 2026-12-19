/**
 * Oh My Gracious – Google Apps Script mail relay (HTML version).
 *
 * The website posts JSON: { secret, to, subject, body, html }.
 * "body" is the plain-text version; "html" is the branded card email.
 *
 * How to update the existing script:
 *  1. Open script.google.com and the Oh My Gracious mail project.
 *  2. Replace the code with this file. Keep the same secret in Project Settings → Script properties
 *     (property name: MAIL_SECRET) – it must match GOOGLE_SCRIPT_MAIL_SECRET on Render.
 *  3. Deploy → Manage deployments → edit the current Web app deployment → Version: New version → Deploy.
 *     Editing the existing deployment keeps the same URL, so nothing changes on Render.
 */
function doPost(e) {
  var out = function (obj) {
    return ContentService.createTextOutput(JSON.stringify(obj)).setMimeType(ContentService.MimeType.JSON);
  };
  try {
    var data = JSON.parse(e.postData.contents || '{}');
    var secret = PropertiesService.getScriptProperties().getProperty('MAIL_SECRET');
    if (!secret || data.secret !== secret) return out({ ok: false, error: 'unauthorized' });
    if (!data.to || !data.subject) return out({ ok: false, error: 'missing fields' });

    var options = { name: 'Oh My Gracious' };
    if (data.html) options.htmlBody = data.html;
    MailApp.sendEmail(String(data.to), String(data.subject), String(data.body || ''), options);
    return out({ ok: true });
  } catch (err) {
    return out({ ok: false, error: 'send failed' });
  }
}
