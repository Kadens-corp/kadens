import { Controller } from '@hotwired/stimulus';

/*
 * Le rôle de chaque muscle d'un exercice, choisi en touchant sa pastille.
 *
 * Le serveur rend deux groupes de cases : les zones travaillées, et celles qui
 * sont principales. Ce contrôleur masque le second et le pilote depuis le
 * premier. Un muscle passe par trois états :
 *   - éteint → secondaire (principal s'il n'y en a encore aucun) ;
 *   - secondaire → principal ;
 *   - principal → éteint.
 *
 * Il reste toujours au moins un principal : éteindre le dernier promeut le
 * premier secondaire. Les cases restent la seule source : rien d'autre n'est
 * envoyé, et une page rendue après une erreur repart du bon état.
 *
 * Cibles :
 *   - areas   : le groupe des zones travaillées
 *   - primary : le groupe des zones principales
 */
export default class extends Controller {
    static targets = ['areas', 'primary'];

    connect() {
        if (!this.hasAreasTarget || !this.hasPrimaryTarget) return;

        this.primaryRow = this.primaryTarget.closest('.kd-field');
        this.primaryRow.hidden = true;

        this.status = document.createElement('p');
        this.status.className = 'kd-help';
        this.status.setAttribute('aria-live', 'polite');
        this.areasTarget.after(this.status);

        this.onChange = (event) => this.cycle(event.target);
        this.areasTarget.addEventListener('change', this.onChange);
        this.render();
    }

    disconnect() {
        if (!this.status) return;
        this.areasTarget.removeEventListener('change', this.onChange);
        this.status.remove();
        this.primaryRow.hidden = false;
    }

    /** `box` a déjà basculé quand `change` arrive : son état d'avant est l'inverse. */
    cycle(box) {
        const main = this.mainBoxOf(box);

        if (box.checked) {
            main.checked = !this.boxes().some((b) => b !== box && this.isMain(b));
        } else if (!main.checked) {
            box.checked = true;
            main.checked = true;
        } else {
            main.checked = false;
            this.keepOneMain();
        }

        this.render();
    }

    keepOneMain() {
        const on = this.boxes().filter((b) => b.checked);
        if (on.length > 0 && !on.some((b) => this.isMain(b))) {
            this.mainBoxOf(on[0]).checked = true;
        }
    }

    render() {
        const main = [];
        const secondary = [];

        this.boxes().forEach((box) => {
            const label = this.labelOf(box);
            const name = label.textContent.trim();
            const isMain = this.isMain(box);

            label.classList.toggle('kd-label--main', isMain);
            if (box.checked) {
                (isMain ? main : secondary).push(name);
                box.setAttribute('aria-label', `${name}, ${isMain ? 'principal' : 'secondaire'}`);
            } else {
                box.removeAttribute('aria-label');
            }
        });

        this.status.textContent = this.sentence(main, secondary);
    }

    sentence(main, secondary) {
        if (main.length === 0) return 'Touche un muscle pour le choisir, retouche-le pour changer son rôle.';

        const parts = [`${main.length > 1 ? 'Principaux' : 'Principal'} : ${main.join(', ')}.`];
        if (secondary.length > 0) {
            parts.push(`${secondary.length > 1 ? 'Secondaires' : 'Secondaire'} : ${secondary.join(', ')}.`);
        }

        return parts.join(' ');
    }

    boxes() {
        return [...this.areasTarget.querySelectorAll('input[type="checkbox"]')];
    }

    mainBoxOf(box) {
        return [...this.primaryTarget.querySelectorAll('input[type="checkbox"]')].find((b) => b.value === box.value);
    }

    isMain(box) {
        return box.checked && this.mainBoxOf(box).checked;
    }

    labelOf(box) {
        return this.areasTarget.querySelector(`label[for="${box.id}"]`);
    }
}
