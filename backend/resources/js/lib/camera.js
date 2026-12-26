/**
 * Takes one photo. Phones and tablets open their own camera app; a computer shows its webcam in a dialog.
 * labels = {shoot, close}; onPhoto(File); onError() when there is no camera or it was refused.
 */
export function takePhoto(labels, onPhoto, onError) {
    if (matchMedia('(pointer: coarse)').matches) {
        const input = Object.assign(document.createElement('input'), { type: 'file', accept: 'image/*' });
        input.setAttribute('capture', 'environment');
        input.addEventListener('change', () => { input.remove(); if (input.files[0]) onPhoto(input.files[0]); });
        input.addEventListener('cancel', () => input.remove());
        input.hidden = true;
        document.body.append(input); // iOS drops the change event of an input that is not in the page
        input.click();
        return;
    }
    if (!navigator.mediaDevices?.getUserMedia) { onError(); return; }
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1280 } } }).then((stream) => {
        const d = document.createElement('dialog');
        d.className = 'm-auto w-[min(92vw,640px)] rounded-2xl bg-white p-4 shadow-xl backdrop:bg-black/60';
        d.setAttribute('aria-label', labels.shoot);
        d.innerHTML = '<video autoplay playsinline muted class="aspect-video w-full rounded-xl bg-black object-contain"></video>'
            + '<div class="mt-4 flex justify-center gap-2"><button type="button" class="btn btn-primary" data-shoot disabled></button><button type="button" class="btn btn-secondary" data-close></button></div>';
        const video = d.querySelector('video'), shoot = d.querySelector('[data-shoot]'), close = d.querySelector('[data-close]');
        shoot.textContent = labels.shoot;
        close.textContent = labels.close;
        video.srcObject = stream;
        video.addEventListener('loadeddata', () => { shoot.disabled = false; shoot.focus(); });
        close.addEventListener('click', () => d.close());
        d.addEventListener('close', () => { stream.getTracks().forEach((t) => t.stop()); d.remove(); });
        shoot.addEventListener('click', () => {
            const c = Object.assign(document.createElement('canvas'), { width: video.videoWidth, height: video.videoHeight });
            c.getContext('2d').drawImage(video, 0, 0);
            c.toBlob((b) => { d.close(); if (b) onPhoto(new File([b], 'camera.jpg', { type: 'image/jpeg' })); else onError(); }, 'image/jpeg', 0.9);
        });
        document.body.append(d);
        d.showModal();
    }).catch(onError);
}
