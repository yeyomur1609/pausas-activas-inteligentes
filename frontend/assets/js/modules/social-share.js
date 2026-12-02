/**
 * Módulo de Compartir Logros y Parques (ES Module) — Pausas Activas Inteligentes
 * Sin SDKs externos de redes sociales (privacidad y rendimiento por diseño).
 * Prioriza Web Share API (navigator.share) y ofrece modal accesible WCAG 2.2 AA en escritorio.
 */
import { announceToScreenReader, getFocusableElements, showToast } from './ui.js';

const PRODUCTION_PUBLIC_ORIGIN = 'https://pausas-activas-inteligentes.vercel.app';
const MODAL_BACKDROP_ID = 'social-share-modal-backdrop';

let shareModalRefs = null;
let currentSharePayload = null;
let lastFocusedBeforeModal = null;
let copyResetTimerId = null;
let documentKeydownBound = false;
let inertRestorers = [];

function isLocalHostname(hostname) {
  return hostname === 'localhost' || hostname === '127.0.0.1' || hostname === '[::1]';
}

function toCanonicalCleanPath(pathWithQuery) {
  const qIdx = pathWithQuery.indexOf('?');
  const pathPart = qIdx === -1 ? pathWithQuery : pathWithQuery.slice(0, qIdx);
  const queryPart = qIdx === -1 ? '' : pathWithQuery.slice(qIdx);

  const normalized = pathPart.startsWith('/') ? pathPart : `/${pathPart}`;
  if (normalized === '/index.html') {
    return `/${queryPart}`;
  }
  if (/^\/(rutinas|parques|chatbot|ajustes|legal|login)\.html$/i.test(normalized)) {
    return `${normalized.replace(/\.html$/i, '')}${queryPart}`;
  }
  return `${normalized}${queryPart}`;
}

export function buildPublicShareUrl(pathOrUrl = '') {
  const raw = String(pathOrUrl || '').trim();
  if (/^https?:\/\//i.test(raw)) {
    return raw;
  }

  const origin =
    typeof window !== 'undefined' && window.location && window.location.origin
      ? isLocalHostname(window.location.hostname || '')
        ? PRODUCTION_PUBLIC_ORIGIN
        : window.location.origin
      : PRODUCTION_PUBLIC_ORIGIN;

  if (raw) {
    return `${origin}${toCanonicalCleanPath(raw)}`;
  }

  if (typeof window !== 'undefined' && window.location) {
    const seg = (window.location.pathname || '/').split('/').pop() || '';
    return `${origin}${toCanonicalCleanPath(seg || '/')}`;
  }

  return `${PRODUCTION_PUBLIC_ORIGIN}/`;
}

function normalizeShareInput({ titulo, texto, url } = {}) {
  const cleanTitle = String(titulo || 'Pausas Activas Inteligentes').trim();
  const cleanText = String(
    texto || 'Cuidando mi postura y bienestar ergonómico con Pausas Activas Inteligentes.'
  ).trim();
  const cleanUrl = buildPublicShareUrl(url);

  return {
    titulo: cleanTitle,
    texto: cleanText,
    url: cleanUrl,
    resumenPortapapeles: `${cleanTitle}\n${cleanText}\n${cleanUrl}`
  };
}

function buildIntentLinks(payload) {
  const textoConTitulo = `${payload.titulo} — ${payload.texto}`;
  const whatsappTexto = `${payload.titulo}\n${payload.texto}\n${payload.url}`;

  return {
    whatsapp: `https://wa.me/?text=${encodeURIComponent(whatsappTexto)}`,
    twitter: `https://twitter.com/intent/tweet?text=${encodeURIComponent(textoConTitulo)}&url=${encodeURIComponent(payload.url)}`,
    telegram: `https://t.me/share/url?url=${encodeURIComponent(payload.url)}&text=${encodeURIComponent(textoConTitulo)}`,
    linkedin: `https://www.linkedin.com/sharing/share-offsite/?url=${encodeURIComponent(payload.url)}`
  };
}

async function copyTextToClipboard(text) {
  if (typeof navigator !== 'undefined' && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
    await navigator.clipboard.writeText(text);
    return;
  }

  const helper = document.createElement('textarea');
  helper.value = text;
  helper.setAttribute('readonly', '');
  helper.className = 'sr-only';
  document.body.appendChild(helper);
  helper.select();
  const ok = document.execCommand('copy');
  document.body.removeChild(helper);
  if (!ok) {
    throw new Error('No se pudo copiar al portapapeles.');
  }
}

function setBackgroundInert(enable) {
  if (!document.body) return;
  if (enable) {
    if (inertRestorers.length > 0) return;
    inertRestorers = [];
    Array.from(document.body.children).forEach((el) => {
      if (
        el.id === MODAL_BACKDROP_ID ||
        el.id === 'app-toast' ||
        el.id === 'a11y-live-announcer'
      ) {
        return;
      }
      const prevInert = Boolean(el.inert);
      const prevAriaHidden = el.getAttribute('aria-hidden');
      inertRestorers.push({ el, prevInert, prevAriaHidden });
      try {
        el.inert = true;
      } catch (_err) {}
      el.setAttribute('aria-hidden', 'true');
    });
  } else {
    inertRestorers.forEach(({ el, prevInert, prevAriaHidden }) => {
      try {
        el.inert = prevInert;
      } catch (_err) {}
      if (prevAriaHidden === null) {
        el.removeAttribute('aria-hidden');
      } else {
        el.setAttribute('aria-hidden', prevAriaHidden);
      }
    });
    inertRestorers = [];
  }
}

function handleDocumentModalKeydown(e) {
  if (!shareModalRefs || !shareModalRefs.backdrop || shareModalRefs.backdrop.classList.contains('hidden')) {
    return;
  }

  if (e.key === 'Escape') {
    e.preventDefault();
    e.stopImmediatePropagation();
    cerrarModalCompartir(true);
    return;
  }

  if (e.key === 'Tab' && shareModalRefs.dialog) {
    const focusables = getFocusableElements(shareModalRefs.dialog);
    if (focusables.length === 0) {
      e.preventDefault();
      shareModalRefs.dialog.focus();
      return;
    }
    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    if (!shareModalRefs.dialog.contains(document.activeElement)) {
      e.preventDefault();
      first.focus();
      return;
    }
    if (e.shiftKey && document.activeElement === first) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
      e.preventDefault();
      first.focus();
    }
  }
}

export function cerrarModalCompartir(restoreFocus = true) {
  if (!shareModalRefs || !shareModalRefs.backdrop) return;
  if (shareModalRefs.backdrop.classList.contains('hidden')) return;

  shareModalRefs.backdrop.classList.add('hidden');
  setBackgroundInert(false);
  if (document.body) {
    document.body.classList.remove('social-modal-open');
  }
  if (copyResetTimerId !== null) {
    window.clearTimeout(copyResetTimerId);
    copyResetTimerId = null;
  }

  if (restoreFocus && lastFocusedBeforeModal && document.contains(lastFocusedBeforeModal)) {
    lastFocusedBeforeModal.focus();
  }
  lastFocusedBeforeModal = null;
}

const SHARE_ICONS = Object.freeze({
  copy: '<svg class="social-share-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>',
  check: '<svg class="social-share-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m20 6-11 11-5-5"/></svg>',
  whatsapp: '<svg class="social-share-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8 8.5 8.5 0 1 1 17 0Z"/></svg>',
  x: '<svg class="social-share-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4l16 16"/><path d="M20 4 4 20"/></svg>',
  telegram: '<svg class="social-share-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg>',
  linkedin: '<svg class="social-share-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><path d="M8 11v5"/><path d="M8 8v.01"/><path d="M12 16v-5"/><path d="M16 16v-3a2 2 0 0 0-4 0"/></svg>'
});

function setCopyButtonLabel(btnCopy, copied) {
  if (!btnCopy) return;
  btnCopy.innerHTML = copied
    ? `${SHARE_ICONS.check}<span>Enlace y resumen copiados</span>`
    : `${SHARE_ICONS.copy}<span>Copiar enlace y resumen</span>`;
}

function ensureShareModal() {
  if (shareModalRefs && document.body.contains(shareModalRefs.backdrop)) {
    return shareModalRefs;
  }

  const existing = document.getElementById(MODAL_BACKDROP_ID);
  if (existing) {
    existing.remove();
  }

  const backdrop = document.createElement('div');
  backdrop.id = MODAL_BACKDROP_ID;
  backdrop.className = 'modal-backdrop social-share-backdrop hidden';
  backdrop.setAttribute('role', 'presentation');
  backdrop.innerHTML = `
    <div
      id="social-share-dialog"
      class="modal-dialog social-share-dialog"
      role="dialog"
      aria-modal="true"
      aria-labelledby="social-share-modal-title"
      aria-describedby="social-share-modal-preview"
      tabindex="-1"
    >
      <header class="modal-header">
        <h2 id="social-share-modal-title" class="module-card-title">Compartir</h2>
        <button type="button" id="btn-close-social-share" class="btn btn-secondary btn-icon-circle" aria-label="Cerrar ventana de compartir"><span aria-hidden="true">✕</span></button>
      </header>

      <div id="social-share-modal-preview" class="social-share-preview-box">
        <strong id="social-share-preview-title" class="social-share-preview-title"></strong>
        <p id="social-share-preview-text" class="module-card-desc"></p>
        <p id="social-share-preview-url" class="social-share-preview-url"></p>
      </div>

      <div class="social-share-grid" role="group" aria-label="Opciones para compartir en redes sociales">
        <a id="share-link-whatsapp" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-secondary social-share-btn">
          ${SHARE_ICONS.whatsapp}
          <span>WhatsApp<span class="sr-only"> (se abre en una nueva pestaña)</span></span>
        </a>
        <a id="share-link-twitter" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-secondary social-share-btn">
          ${SHARE_ICONS.x}
          <span>X / Twitter<span class="sr-only"> (se abre en una nueva pestaña)</span></span>
        </a>
        <a id="share-link-telegram" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-secondary social-share-btn">
          ${SHARE_ICONS.telegram}
          <span>Telegram<span class="sr-only"> (se abre en una nueva pestaña)</span></span>
        </a>
        <a id="share-link-linkedin" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-secondary social-share-btn">
          ${SHARE_ICONS.linkedin}
          <span>LinkedIn<span class="sr-only"> (se abre en una nueva pestaña)</span></span>
        </a>
      </div>

      <div class="social-share-footer">
        <button type="button" id="btn-social-share-copy" class="btn btn-primary btn-block">
          ${SHARE_ICONS.copy}<span>Copiar enlace y resumen</span>
        </button>
      </div>
    </div>
  `;

  document.body.appendChild(backdrop);

  const dialog = backdrop.querySelector('#social-share-dialog');
  const modalTitle = backdrop.querySelector('#social-share-modal-title');
  const btnClose = backdrop.querySelector('#btn-close-social-share');
  const btnCopy = backdrop.querySelector('#btn-social-share-copy');
  const previewTitle = backdrop.querySelector('#social-share-preview-title');
  const previewText = backdrop.querySelector('#social-share-preview-text');
  const previewUrl = backdrop.querySelector('#social-share-preview-url');
  const linkWhatsapp = backdrop.querySelector('#share-link-whatsapp');
  const linkTwitter = backdrop.querySelector('#share-link-twitter');
  const linkTelegram = backdrop.querySelector('#share-link-telegram');
  const linkLinkedin = backdrop.querySelector('#share-link-linkedin');

  backdrop.addEventListener('click', (e) => {
    if (e.target === backdrop) {
      cerrarModalCompartir(true);
    }
  });

  if (btnClose) {
    btnClose.addEventListener('click', () => cerrarModalCompartir(true));
  }

  if (btnCopy) {
    btnCopy.addEventListener('click', async () => {
      if (!currentSharePayload) return;
      try {
        await copyTextToClipboard(currentSharePayload.resumenPortapapeles);
        setCopyButtonLabel(btnCopy, true);
        showToast('Enlace y resumen copiados al portapapeles.', 'success');
        announceToScreenReader('Enlace y resumen copiados al portapapeles.');
        if (copyResetTimerId !== null) {
          window.clearTimeout(copyResetTimerId);
        }
        copyResetTimerId = window.setTimeout(() => {
          copyResetTimerId = null;
          setCopyButtonLabel(btnCopy, false);
        }, 2500);
      } catch (_err) {
        showToast('No se pudo copiar automáticamente. Selecciona y copia el enlace manualmente.', 'error');
      }
    });
  }

  if (!documentKeydownBound) {
    documentKeydownBound = true;
    // Fase de captura para interceptar Escape antes de otros listeners globales (p. ej. ui.js)
    document.addEventListener('keydown', handleDocumentModalKeydown, true);
  }

  shareModalRefs = {
    backdrop,
    dialog,
    modalTitle,
    btnClose,
    btnCopy,
    previewTitle,
    previewText,
    previewUrl,
    linkWhatsapp,
    linkTwitter,
    linkTelegram,
    linkLinkedin
  };

  return shareModalRefs;
}

function openShareModal(payload, modalTitleText = 'Compartir') {
  const refs = ensureShareModal();
  currentSharePayload = payload;
  lastFocusedBeforeModal = document.activeElement;

  const intents = buildIntentLinks(payload);
  if (refs.modalTitle) refs.modalTitle.textContent = modalTitleText || 'Compartir';
  if (refs.previewTitle) refs.previewTitle.textContent = payload.titulo;
  if (refs.previewText) refs.previewText.textContent = payload.texto;
  if (refs.previewUrl) refs.previewUrl.textContent = payload.url;

  if (refs.linkWhatsapp) refs.linkWhatsapp.setAttribute('href', intents.whatsapp);
  if (refs.linkTwitter) refs.linkTwitter.setAttribute('href', intents.twitter);
  if (refs.linkTelegram) refs.linkTelegram.setAttribute('href', intents.telegram);
  if (refs.linkLinkedin) refs.linkLinkedin.setAttribute('href', intents.linkedin);
  setCopyButtonLabel(refs.btnCopy, false);

  refs.backdrop.classList.remove('hidden');
  setBackgroundInert(true);
  if (document.body) {
    document.body.classList.add('social-modal-open');
  }

  const focusables = getFocusableElements(refs.dialog);
  if (focusables.length > 0) {
    focusables[0].focus();
  } else if (refs.dialog) {
    refs.dialog.focus();
  }
  announceToScreenReader('Ventana para compartir abierta.');
}

/**
 * Comparte un logro, rutina o parque recomendado.
 * Prioriza Web Share API (navigator.share) y utiliza modal accesible de respaldo en escritorio.
 *
 * @param {{ titulo?: string, texto?: string, url?: string }} opciones
 */
export async function compartirLogro({ titulo, texto, url, modalTitle = 'Compartir' } = {}) {
  const payload = normalizeShareInput({ titulo, texto, url });

  if (typeof navigator !== 'undefined' && typeof navigator.share === 'function') {
    const webShareData = {
      title: payload.titulo,
      text: payload.texto,
      url: payload.url
    };

    let canUseNative = true;
    if (typeof navigator.canShare === 'function') {
      try {
        canUseNative = Boolean(navigator.canShare(webShareData));
      } catch (_err) {
        canUseNative = false;
      }
    }

    if (canUseNative) {
      try {
        await navigator.share(webShareData);
        showToast('¡Compartido con éxito!', 'success');
        announceToScreenReader('Contenido compartido correctamente.');
        return { shared: true, method: 'web_share' };
      } catch (err) {
        if (err && err.name === 'AbortError') {
          return { shared: false, cancelled: true, method: 'web_share' };
        }
        // Si el navegador bloquea o falla Web Share, abrir modal accesible de respaldo
      }
    }
  }

  openShareModal(payload, modalTitle);
  return { shared: true, method: 'modal' };
}
