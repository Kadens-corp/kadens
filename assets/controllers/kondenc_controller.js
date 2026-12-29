import { Controller } from '@hotwired/stimulus';

/*
 * Le KondenC (#142). Les mêmes cartes, deux façons de les parcourir.
 *
 * ## Téléphone (`is-story`) : une carte à la fois, comme sur Instagram
 * - Toucher la droite avance, la gauche recule ; les flèches aussi. Toucher la
 *   droite sur la dernière carte quitte le KondenC.
 * - Le segment de la carte se remplit en CSS, et c'est la FIN de son animation
 *   qui fait avancer : la durée n'est écrite qu'une fois, dans kondenc.css.
 *   Mettre l'animation en pause suffit donc à arrêter le défilement.
 * - Appuyer longtemps met en pause, et relâcher ne change pas de carte.
 * - Mouvement réduit : pas d'animation, donc pas de défilement automatique.
 *
 * ## Ordinateur (`is-steps`) : un écran par carte, qu'on fait défiler
 * - Rien n'avance seul. Molette, flèches, espace ou points à droite.
 * - Les animations d'une carte attendent, en pause sur leur première image, que
 *   l'écran soit là. Une carte entièrement sortie est rembobinée, donc rejouée.
 *
 * Rien n'est chargé : toutes les cartes sont dans la page.
 */
const HOLD_MS = 300;
const COUNT_MS = 1500;
/** La même condition que dans kondenc.css, où elle place les cartes. */
const WIDE = '(min-width: 1024px) and (min-aspect-ratio: 11/10)';
/** Part visible à partir de laquelle un écran est « le bon ». */
const ON_SCREEN = 0.6;
/** Sous cette part, il est sorti. Pas zéro : la carte voisine TOUCHE l'écran, et `isIntersecting` la dit visible. */
const GONE = 0.01;

export default class extends Controller {
    static targets = ['stage', 'card', 'segment', 'pause', 'close', 'status', 'count', 'dot', 'counter'];

    connect() {
        if (this.cardTargets.length < 2) return;

        this.index = 0;
        this.wide = window.matchMedia(WIDE);
        this.onWide = () => this.arrange();
        this.wide.addEventListener('change', this.onWide);
        this.arrange();
    }

    disconnect() {
        cancelAnimationFrame(this.frame);
        this.wide?.removeEventListener('change', this.onWide);
        this.observer?.disconnect();
        this.element.classList.remove('is-story', 'is-steps');
        this.cardTargets.forEach((card) => { card.hidden = false; });
        this.countTargets.forEach((element) => { element.textContent = element.dataset.final ?? element.textContent; });
    }

    /** Choisit le mode, en gardant la carte en cours : une fenêtre se redimensionne. */
    arrange() {
        const steps = this.wide.matches;
        this.observer?.disconnect();
        this.element.classList.toggle('is-steps', steps);
        this.element.classList.toggle('is-story', !steps);
        if (!steps) {
            this.show(this.index);

            return;
        }

        const { index } = this;
        this.goal = null;
        this.cardTargets.forEach((card) => {
            card.hidden = false;
            card.classList.remove('is-on');
        });
        this.rewind(this.cardTargets);
        this.stageTarget.scrollTo({ top: this.cardTargets[index].offsetTop, behavior: 'instant' });
        this.observer = new IntersectionObserver((entries) => this.scrolled(entries), {
            root: this.stageTarget,
            threshold: [GONE, ON_SCREEN],
        });
        this.cardTargets.forEach((card) => this.observer.observe(card));
    }

    // --- Avancer, reculer -------------------------------------------------

    next() {
        if (this.wasHeld()) return;
        // Après le récap, il n'y a plus rien à voir : on quitte, comme une story.
        if (this.index === this.cardTargets.length - 1) this.closeTarget.click();
        else this.show(this.index + 1);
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
        if (!this.wide || document.querySelector('dialog[open]')) return;

        const steps = this.element.classList.contains('is-steps');
        // Espace appuie sur le bouton qui a le focus, il ne défile pas.
        const space = event.key === ' ' && !event.target.closest?.('a, button');
        const forward = event.key === 'ArrowRight' || (steps && (space || ['ArrowDown', 'PageDown'].includes(event.key)));
        const back = event.key === 'ArrowLeft' || (steps && ['ArrowUp', 'PageUp'].includes(event.key));

        if (forward || back) this.move(forward ? 1 : -1);
        else if (event.key === 'Escape') this.closeTarget.click();
        else return;

        event.preventDefault();
    }

    move(by) {
        const from = this.goal ?? this.index;
        const to = Math.min(this.cardTargets.length - 1, Math.max(0, from + by));
        if (this.element.classList.contains('is-steps')) this.scrollTo(to);
        else this.show(to);
    }

    show(index) {
        this.cardTargets.forEach((card, i) => { card.hidden = i !== index; });
        this.enter(index);
    }

    /** Tout ce qui suit la carte en cours, dans les deux modes. */
    enter(index) {
        this.mark(this.cardTargets[index]);
        this.play(this.cardTargets[index]);
    }

    mark(card) {
        const index = this.cardTargets.indexOf(card);
        this.index = index;
        this.segmentTargets.forEach((segment, i) => {
            segment.classList.toggle('is-done', i < index);
            segment.classList.toggle('is-current', i === index);
        });

        this.element.dataset.tone = card.dataset.tone;
        this.statusTarget.textContent = `${card.getAttribute('aria-label')}, carte ${index + 1} sur ${this.cardTargets.length}`;
        this.counterTarget.textContent = [index + 1, this.cardTargets.length].map((n) => String(n).padStart(2, '0')).join(' / ');
        this.dotTargets.forEach((dot, i) => {
            if (i === index) dot.setAttribute('aria-current', 'step');
            else dot.removeAttribute('aria-current');
        });
    }

    play(card) {
        this.countTargets.filter((element) => card.contains(element)).forEach((element) => {
            cancelAnimationFrame(this.frame);
            element.dataset.final ??= element.textContent;
            element.textContent = element.dataset.final;
            this.countUp(element);
        });
    }

    // --- Un écran par carte -----------------------------------------------

    jump({ params }) {
        this.scrollTo(params.index);
    }

    /** `goal` : deux appuis rapides avancent de deux, même si l'écran glisse encore. */
    scrollTo(index) {
        this.goal = index;
        this.stageTarget.scrollTo({ top: this.cardTargets[index].offsetTop, behavior: this.still() ? 'instant' : 'smooth' });
    }

    scrolled(entries) {
        entries.forEach(({ target: card, intersectionRatio }) => {
            if (intersectionRatio < GONE) {
                if (card.classList.contains('is-on')) {
                    card.classList.remove('is-on');
                    this.rewind([card]);
                }
            } else if (intersectionRatio >= ON_SCREEN && !card.classList.contains('is-on')) {
                card.classList.add('is-on');
                this.enter(this.cardTargets.indexOf(card));
            } else if (intersectionRatio >= ON_SCREEN) {
                // On revient sur une carte à peine quittée : rien à rejouer.
                this.mark(card);
            }
        });
        if (this.index === this.goal) this.goal = null;
    }

    /** Retirer puis remettre le contenu recrée ses animations, à zéro. */
    rewind(cards) {
        const contents = cards.map((card) => card.firstElementChild);
        contents.forEach((content) => { content.hidden = true; });
        void this.element.offsetWidth;
        contents.forEach((content) => { content.hidden = false; });
        if (this.still()) return;
        this.countTargets.filter((element) => cards.some((card) => card.contains(element))).forEach((element) => {
            element.dataset.final ??= element.textContent;
            element.textContent = '0';
        });
    }

    still() {
        return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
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
        if (!value || this.still()) return;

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
