'use strict';
// Gallery upload: shows a preview and shrinks large phone photos before sending,
// so uploads are quick on mobile data. The server re-processes every photo anyway.
(() => {
  const input = document.getElementById('photoFile');
  if (!input) return;
  const preview = document.getElementById('photoPreview'), text = document.getElementById('photoDropText');
  const title = document.getElementById('photoTitle');
  const MAX = 2400;
  input.addEventListener('change', async () => {
    const file = input.files && input.files[0];
    if (!file) return;
    preview.src = URL.createObjectURL(file); preview.hidden = false; text.hidden = true;
    if (title && !title.value) title.focus();
    if (file.size < 1.5e6 || !window.createImageBitmap || !window.DataTransfer) return;
    try {
      const bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
      const scale = Math.min(1, MAX / Math.max(bmp.width, bmp.height));
      const canvas = document.createElement('canvas');
      canvas.width = Math.round(bmp.width * scale); canvas.height = Math.round(bmp.height * scale);
      canvas.getContext('2d').drawImage(bmp, 0, 0, canvas.width, canvas.height);
      const blob = await new Promise(r => canvas.toBlob(r, 'image/jpeg', 0.9));
      if (!blob || blob.size >= file.size) return;
      const dt = new DataTransfer();
      dt.items.add(new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }));
      input.files = dt.files;
    } catch (_) { /* keep the original file */ }
  });
})();
