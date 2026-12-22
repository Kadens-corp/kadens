import { Controller } from '@hotwired/stimulus';

/*
 * Le KondenC (#142) en stories : une carte à la fois, comme sur Instagram.
 *
 * - Toucher la droite avance, la gauche recule ; les flèches aussi.
 * - Le segment de la carte se remplit en CSS, et c'est la FIN de son animation
 *   qui fait avancer : la durée n'est écrite qu'une fois, dans kondenc.css.
 *   Mettre l'animation en pause suffit donc à arrêter le défilement.
 * - Appuyer longtemps met en pause, et relâcher ne change pas de carte.
 * - Mouvement réduit : pas d'animation, donc pas de défilement automatique.
 *
 * Rien n'est chargé : toutes les cartes sont dans la page.
 */
const HOLD_MS = 300;
const COUNT_MS = 1500;

export default class extends Controller {
    static targets = ['card', 'segment', 'pause', 'close', 'status', 'count'];

    connect() {
        if (this.cardTargets.length < 2) return;

        this.element.classList.add('is-story');
        this.show(0);
    }

    disconnect() {
        cancelAnimationFrame(this.frame);
        this.element.classList.remove('is-story');
        this.cardTargets.forEach((card) => { card.hidden = false; });
    }

    // --- Avancer, reculer -------------------------------------------------

    next() {
        if (this.wasHeld()) return;
        // Après le récap, on revient à la une.
        this.show((this.index + 1) % this.cardTargets.length);
    }

    previous() {
        if (this.wasHeld()) return;
        this.show(Math.max(0, this.index - 1));
    }

    /** Le segment est plein. Le récap reste : c'est la carte qu'on capture. */
    advance() {
        if (this.index < this.cardTargets.length - 1) this.show(this.index + 1);
    }

    key(event) {
        if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey) return;
        // Une modale ouverte par dessus (message, badge) garde ses touches.
        if (!this.element.classList.contains('is-story') || document.querySelector('dialog[open]')) return;

        if (event.key === 'ArrowRight') this.show(Math.min(this.cardTargets.length - 1, this.index + 1));
        else if (event.key === 'ArrowLeft') this.show(Math.max(0, this.index - 1));
        else if (event.key === 'Escape') this.closeTarget.click();
        else return;

        event.preventDefault();
    }

    show(index) {
        this.index = index;
        this.cardTargets.forEach((card, i) => { card.hidden = i !== index; });
        this.segmentTargets.forEach((segment, i) => {
            segment.classList.toggle('is-done', i < index);
            segment.classList.toggle('is-current', i === index);
        });

        const card = this.cardTargets[index];
        this.element.dataset.tone = card.dataset.tone;
        this.statusTarget.textContent = `${card.getAttribute('aria-label')}, carte ${index + 1} sur ${this.cardTargets.length}`;

        cancelAnimationFrame(this.frame);
        this.countTargets.forEach((element) => {
            element.dataset.final ??= element.textContent;
            element.textContent = element.dataset.final;
            if (card.contains(element)) this.countUp(element);
        });
    }

    // --- Pause ------------------------------------------------------------

    toggle() {
        const paused = this.element.classList.toggle('is-paused');
        this.pauseTarget.setAttribute('aria-pressed', String(paused));
    }

    hold() {
        this.heldSince = performance.now();
        this.element.classList.add('is-held');
    }

    release() {
        this.element.classList.remove('is-held');
        if (this.heldSince) this.heldFor = performance.now() - this.heldSince;
        this.heldSince = null;
    }

    /** Le `click` arrive après le relâchement : celui d'un appui long ne navigue pas. */
    wasHeld() {
        const held = (this.heldFor ?? 0) > HOLD_MS;
        this.heldFor = 0;

        return held;
    }

    /** Le menu de l'appui long, sur Android. */
    ignore(event) {
        event.preventDefault();
    }

    visibility() {
        this.element.classList.toggle('is-away', document.hidden);
    }

    // --- Le compteur du tonnage -------------------------------------------

    countUp(element) {
        const final = element.dataset.final;
        const value = Number(final.replace(/\D/g, ''));
        if (!value || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

        const start = performance.now();
        const tick = (now) => {
            const part = Math.min(1, Math.max(0, (now - start) / COUNT_MS));
            if (part === 1) {
                element.textContent = final;

                return;
            }
            const current = Math.round(value * (1 - (1 - part) ** 4));
            element.textContent = String(current).replace(/\B(?=(\d{3})+$)/g, '\u00a0');
            this.frame = requestAnimationFrame(tick);
        };
        this.frame = requestAnimationFrame(tick);
    }
}
