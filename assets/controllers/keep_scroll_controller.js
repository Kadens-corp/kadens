import { Controller } from '@hotwired/stimulus';

/*
 * Garde le défilement quand un <turbo-frame> change de hauteur.
 *
 *   <turbo-frame data-controller="keep-scroll" data-action="turbo:before-frame-render->keep-scroll#hold turbo:load@document->keep-scroll#remember">
 *
 * En bas de page, un contenu plus court raccourcit le document, et le navigateur
 * remonte pour ne pas dépasser : la page saute sous les yeux. On laisse alors au
 * frame juste la hauteur qui manque, et rien si rien ne manque.
 *
 * Tout se joue dans le rendu du frame, avant que le navigateur ne peigne.
 *
 * `remember` : un frame qui change l'adresse (`data-turbo-action`) ouvre une
 * nouvelle entrée d'historique, et Turbo n'y note la position qu'au prochain
 * défilement. Sans défilement, revenir sur la page la rouvrirait en haut.
 */
export default class extends Controller {
    hold(event) {
        if (event.target !== this.element) return;

        const { render } = event.detail;
        event.detail.render = (current, next) => {
            const top = window.scrollY;
            render(current, next);

            this.element.style.minHeight = '';
            const missing = top + window.innerHeight - document.documentElement.scrollHeight;
            if (missing > 0) {
                this.element.style.minHeight = `${this.element.offsetHeight + Math.ceil(missing)}px`;
            }
            if (window.scrollY !== top) window.scrollTo({ top, behavior: 'instant' });
        };
    }

    remember() {
        window.dispatchEvent(new Event('scroll'));
    }
}
