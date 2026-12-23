import { Controller } from '@hotwired/stimulus';

/*
 * La fiche d'un badge, en grand (#145). Une seule modale pour tout l'onglet :
 * au clic, on y copie le dessin de la carte et la fiche rangée dans son
 * `<template>`. Rien n'est demandé au serveur, tout est déjà dans la page.
 *
 * Le dessin copié garde les `id` de la carte : ses références (dégradés,
 * masques) pointent la même géométrie, le rendu est identique.
 */
export default class extends Controller {
    static targets = ['dialog', 'art', 'body'];

    connect() {
        this.closeBeforeCache = () => this.dialogTarget.open && this.dialogTarget.close();
        document.addEventListener('turbo:before-cache', this.closeBeforeCache);
    }

    disconnect() {
        document.removeEventListener('turbo:before-cache', this.closeBeforeCache);
    }

    open(event) {
        const card = event.currentTarget;
        const template = document.getElementById(event.params.id);
        const drawing = card.querySelector('svg');

        if (!template) return;

        this.artTarget.replaceChildren(drawing ? drawing.cloneNode(true) : '');
        this.artTarget.classList.toggle('is-locked', card.classList.contains('is-locked'));
        this.bodyTarget.replaceChildren(template.content.cloneNode(true));
        this.opener = card;
        this.dialogTarget.showModal();
    }

    close() {
        this.dialogTarget.close();
        this.opener?.focus({ preventScroll: true });
    }

    backdrop(event) {
        if (event.target === this.dialogTarget) this.close();
    }
}
