/**
 * Shared hover link preview for nhentai / hitomi links.
 *
 * Two entry points:
 *  - Rendered <a> links inside .note-content (index page): delegated mouseover.
 *  - Plain-text URLs inside the CodeMirror editor (edit page): call
 *    LinkPreview.schedule(url, x, y) from the page's own mousemove logic.
 *
 * Resolves through preview.php (DoH-bypassed proxy) and renders a floating
 * thumbnail near the pointer.
 */
const LinkPreview = (() => {
    const PATTERNS = [
        { re: /nhentai\.(?:net|to)\/g\/(\d+)/i },
        { re: /nhentai\.(?:net|to)\/artist\/([^\/\s?#"']+)/i },
        { re: /hitomi\.la\/galleries\/(\d+)/i },
        { re: /hitomi\.la\/artist\/([^\/\s?#"']+?)(?:-all)?\.html/i }
    ];

    const cache = new Map();   // link -> resolved payload
    const el = document.createElement('div');
    el.className = 'link-preview';
    el.style.display = 'none';
    document.body.appendChild(el);

    let timer = null;
    let token = 0;
    let lastKey = null;

    function isPreviewable(href) {
        return PATTERNS.some(p => p.re.test(href || ''));
    }

    function position(x, y) {
        const w = el.offsetWidth || 260;
        const h = el.offsetHeight || 200;
        let left = x + 16;
        let top = y + 16;
        if (left + w > window.innerWidth - 8) left = Math.max(8, x - w - 16);
        if (top + h > window.innerHeight - 8) top = Math.max(8, y - h - 16);
        el.style.left = left + 'px';
        el.style.top = top + 'px';
    }

    function showLoading(x, y) {
        el.style.display = '';
        el.innerHTML = '<div class="link-preview-loading"><i class="fas fa-circle-notch fa-spin"></i><span>Memuat preview...</span></div>';
        position(x, y);
    }

    function render(data, x, y) {
        if (!data || !data.ok) {
            el.style.display = '';
            el.innerHTML = '<div class="link-preview-loading link-preview-error"><i class="fas fa-ban"></i><span>' +
                (data && data.error ? data.error : 'Preview tidak tersedia') + '</span></div>';
            position(x, y);
            setTimeout(hide, 1500);
            return;
        }
        const img = document.createElement('img');
        img.alt = data.title || '';
        img.onload = () => position(x, y);
        img.src = data.img;
        el.innerHTML = '';
        el.appendChild(img);
        const cap = document.createElement('div');
        cap.className = 'link-preview-caption';
        cap.textContent = data.title || data.info || '';
        cap.title = cap.textContent;
        el.appendChild(cap);
        el.style.display = '';
        position(x, y);
    }

    function hide() {
        clearTimeout(timer);
        timer = null;
        lastKey = null;
        token++;
        el.style.display = 'none';
        el.innerHTML = '';
    }

    function schedule(href, x, y, delay = 300) {
        if (!isPreviewable(href)) return;
        // same link, still visible -> just follow the pointer
        if (href === lastKey && el.style.display !== 'none') {
            position(x, y);
            return;
        }
        clearTimeout(timer);
        const myToken = ++token;
        lastKey = href;
        timer = setTimeout(async () => {
            if (myToken !== token) return;
            if (cache.has(href)) {
                render(cache.get(href), x, y);
                return;
            }
            showLoading(x, y);
            try {
                const res = await fetch('preview.php?action=resolve&u=' + encodeURIComponent(href));
                const data = await res.json();
                if (myToken !== token) return;   // pointer already moved on
                cache.set(href, data);
                render(data, x, y);
            } catch {
                if (myToken === token) render({ ok: false, error: 'Gagal memuat' }, x, y);
            }
        }, delay);
    }

    // ---- rendered links (index page) ----
    document.addEventListener('mouseover', function (e) {
        const a = e.target.closest && e.target.closest('.note-content a');
        if (a) schedule(a.href, e.clientX, e.clientY);
    });
    document.addEventListener('mouseout', function (e) {
        if (e.target.closest && e.target.closest('.note-content a')) hide();
    });
    document.addEventListener('scroll', hide, true);
    window.addEventListener('blur', hide);

    return { schedule, hide, isPreviewable };
})();
