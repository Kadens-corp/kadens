import { Controller } from '@hotwired/stimulus';

/*
 * Un texte qui tient toujours sur une ligne (les noms de badges, #145) : trop
 * long pour sa place, il rapetisse, il ne passe jamais à la ligne. La taille de
 * départ est celle du CSS, ce contrôleur ne fait que la réduire.
 *
 *   <p class="… kd-fit-line" data-controller="fit-line">
 *       <span data-fit-line-target="text">Club des 100</span>
 *   </p>
 *
 * On compare des largeurs de mise en page (`offsetWidth`, `clientWidth`), que
 * les `transform` ne changent pas : la mesure est juste même pendant qu'un
 * ruban se déroule. L'observateur rappelle quand le texte devient visible
 * (scène ou modale masquée), la fenêtre quand elle change de largeur, et les
 * polices quand elles remplacent celle de secours.
 */
export default class extends Controller {
    static targets = ['text'];

    connect() {
        this.fit = this.fit.bind(this);
        this.observer = new ResizeObserver(this.fit);
        this.observer.observe(this.element);
        window.addEventListener('resize', this.fit);
        document.fonts?.ready.then(this.fit);
    }

    disconnect() {
        this.observer.disconnect();
        window.removeEventListener('resize', this.fit);
    }

    fit() {
        if (!this.hasTextTarget) return;

        const { style } = this.element;
        style.fontSize = '';

        const available = this.element.clientWidth;
        const natural = this.textTarget.offsetWidth;
        // Masqué (rien à mesurer), ou déjà à sa place.
        if (available === 0 || natural <= available) return;

        const size = parseFloat(getComputedStyle(this.element).fontSize);
        // Un pixel de marge : `offsetWidth` est arrondi.
        style.fontSize = `${Math.floor(((size * (available - 1)) / natural) * 100) / 100}px`;
    }
}
