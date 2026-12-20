import { Controller } from '@hotwired/stimulus';

/*
 * L'écran de déblocage des badges (#145). Le contenu est déjà dans la page
 * (aucun AJAX) : ce contrôleur ne fait que la mise en scène.
 *
 * - À l'arrivée, la modale s'ouvre en plein écran et joue la première scène.
 * - « Continuer » passe à la suivante ; après la dernière, il poste le
 *   formulaire qui marque tout comme montré (redirection vers la même page).
 * - Les lettres du nom et les confettis sont posés ici : couper un nom en
 *   lettres côté serveur casserait les accents, et les confettis n'ont pas à
 *   peser dans le HTML.
 *
 * Le mouvement est en CSS (`.is-playing`), réduit à rien sous
 * `prefers-reduced-motion`. Turbo met la page en cache avant de naviguer : on
 * ferme la modale juste avant, comme `dialog_controller`.
 */
const PIECES = 36;
const COLORS = ['--color-badge-gold', '--color-badge-gold-light', '--color-badge-gold-deep', '--color-badge-cream', '--color-badge-ribbon'];

export default class extends Controller {
    static targets = ['scene', 'name', 'burst', 'form'];

    connect() {
        this.index = 0;
        this.nameTargets.forEach((name) => this.splitLetters(name));
        this.burstTargets.forEach((burst) => this.scatter(burst));

        this.closeBeforeCache = () => this.element.open && this.element.close();
        document.addEventListener('turbo:before-cache', this.closeBeforeCache);

        // Échap ne remet pas à plus tard : on avance, comme avec le bouton.
        this.element.addEventListener('cancel', (event) => {
            event.preventDefault();
            this.next();
        });

        if (this.sceneTargets.length > 0 && typeof this.element.showModal === 'function') {
            this.element.showModal();
            this.play(0);
        }
    }

    disconnect() {
        document.removeEventListener('turbo:before-cache', this.closeBeforeCache);
    }

    next() {
        if (this.index + 1 < this.sceneTargets.length) {
            this.play(this.index + 1);

            return;
        }

        this.formTarget.requestSubmit();
    }

    play(index) {
        this.sceneTargets.forEach((scene, i) => {
            scene.classList.toggle('is-current', i === index);
            scene.classList.remove('is-playing');
        });

        const scene = this.sceneTargets[index];
        // Relancer les animations : retirer la classe ne suffit pas sans reflow.
        void scene.offsetWidth;
        scene.classList.add('is-playing');
        scene.querySelector('.kd-unlock__continue')?.focus({ preventScroll: true });
        this.index = index;

        if (typeof navigator.vibrate === 'function') {
            window.setTimeout(() => navigator.vibrate(60), 1200);
        }
    }

    splitLetters(element) {
        const text = element.textContent.trim();
        element.setAttribute('aria-label', text);
        element.textContent = '';
        Array.from(text).forEach((char, i) => {
            const letter = document.createElement('span');
            letter.className = 'kd-unlock__letter';
            letter.setAttribute('aria-hidden', 'true');
            letter.textContent = char === ' ' ? '\u00a0' : char;
            letter.style.animationDelay = `${(1.85 + i * 0.06).toFixed(2)}s`;
            element.append(letter);
        });
    }

    scatter(burst) {
        for (let i = 0; i < PIECES; i += 1) {
            const piece = document.createElement('span');
            const size = [4, 6, 8, 10][i % 4];
            const long = i % 3 === 0;
            piece.className = 'kd-unlock__piece';
            piece.style.width = `${size}px`;
            piece.style.height = `${long ? size * 2.4 : size}px`;
            piece.style.background = `var(${COLORS[i % COLORS.length]})`;
            piece.style.setProperty('--dx', `${Math.round((Math.random() - 0.5) * 420)}px`);
            piece.style.setProperty('--dy', `${Math.round((Math.random() - 0.6) * 360)}px`);
            piece.style.setProperty('--r', `${Math.round((Math.random() - 0.5) * 520)}deg`);
            piece.style.animationDelay = `${(1.2 + Math.random() * 0.12).toFixed(2)}s`;
            burst.append(piece);
        }
    }
}
