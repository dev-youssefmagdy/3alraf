/** Shop header: search by photo (attached, or taken with the camera). The photo is made small here, sent once and never stored. */
import $ from 'jquery';
import toastr from 'toastr';
import { takePhoto } from './camera';

/** At most 1024px, JPEG: quick on mobile data, and it turns formats the server does not read (HEIC on iPhone) into one it does. */
async function shrink(file) {
    try {
        const img = await createImageBitmap(file, { imageOrientation: 'from-image' });
        const k = Math.min(1, 1024 / Math.max(img.width, img.height));
        const c = Object.assign(document.createElement('canvas'), { width: Math.round(img.width * k), height: Math.round(img.height * k) });
        const ctx = c.getContext('2d');
        ctx.fillStyle = '#fff'; // a transparent PNG would turn black
        ctx.fillRect(0, 0, c.width, c.height);
        ctx.drawImage(img, 0, 0, c.width, c.height);
        return await new Promise((ok) => c.toBlob((b) => ok(b || file), 'image/jpeg', 0.85));
    } catch {
        return file; // the server decides and answers with the reason
    }
}

$('[data-photo-panel]').each(function () {
    const $p = $(this), t = $p.data('i18n'), $open = $('[data-photo-open]'), $input = $p.find('[data-photo-input]');
    const toggle = (on) => { $p.toggleClass('hidden', !on); $open.attr('aria-expanded', String(on)); if (on) $('[data-suggest]').addClass('hidden'); };
    const busy = (on) => { $p.find('[data-photo-choices]').toggleClass('hidden', on); $p.find('[data-photo-busy]').toggleClass('hidden', !on).toggleClass('flex', on); };
    let working = false;

    const search = async (file) => {
        if (working) return;
        working = true;
        const preview = URL.createObjectURL(file);
        $p.find('[data-photo-preview]').attr('src', preview);
        toggle(true);
        busy(true);
        const body = new FormData();
        body.append('image', await shrink(file), 'photo.jpg');
        $.ajax({ url: $p.data('url'), method: 'POST', data: body, processData: false, contentType: false })
            .done((r) => { location.href = r.url; })
            .fail((xhr) => toastr.error(xhr.responseJSON?.errors?.image?.[0] || (xhr.status === 413 ? t.too_large : t.down)))
            .always(() => { working = false; busy(false); URL.revokeObjectURL(preview); });
    };

    $open.on('click', () => { toggle($p.hasClass('hidden')); if (!$p.hasClass('hidden')) $p.find('[data-photo-take]').trigger('focus'); });
    $p.find('[data-photo-attach]').on('click', () => $input.trigger('click'));
    $p.find('[data-photo-take]').on('click', () => takePhoto({ shoot: t.shoot, close: $p.data('close') }, search, () => toastr.error(t.no_camera)));
    $input.on('change', () => { const f = $input[0].files[0]; $input.val(''); if (f) search(f); });
    $('[data-search-input]').on('input', () => toggle(false));
    $(document).on('click', (e) => { if (!working && !$(e.target).closest('[data-search-form], dialog').length) toggle(false); });
    $(document).on('keydown', (e) => { if (e.key === 'Escape' && !working && !$p.hasClass('hidden')) { toggle(false); $open.trigger('focus'); } });
});
