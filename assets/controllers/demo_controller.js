import { Controller } from '@hotwired/stimulus';

// Démo en direct d'un projet : lance une instance privée, la garde en vie tant que la page est
// ouverte et la ferme quand le visiteur part. Si le signal ne parvient plus, le serveur ferme la
// démo tout seul au bout de 2 minutes.
export default class extends Controller {
    static targets = ['lanceur', 'bouton', 'statut', 'visionneuse', 'cadre', 'compteur', 'lien'];
    static values = { startUrl: String, heartbeatUrl: String, stopUrl: String };

    connect() {
        this.actif = false;
        this.fermeAuDepart = false;
        // Turbo peut restaurer la page depuis son cache avec une démo encore affichée
        this.reinitialiser();

        this.auDepart = () => this.quitter();
        this.auRetour = (evenement) => {
            // Page restaurée par le navigateur après un départ : la démo a déjà été fermée
            if (evenement.persisted && this.fermeAuDepart) {
                this.fermeAuDepart = false;
                this.terminee('La démo a été fermée quand vous avez quitté la page. Vous pouvez en relancer une.');
            }
        };
        this.auChangementDeVisibilite = () => {
            if (this.actif && document.visibilityState === 'visible') {
                this.battement();
            }
        };
        window.addEventListener('pagehide', this.auDepart);
        window.addEventListener('pageshow', this.auRetour);
        document.addEventListener('visibilitychange', this.auChangementDeVisibilite);
    }

    // Changement de page avec Turbo ou retrait de l'élément : on ferme la démo
    disconnect() {
        this.quitter();
        this.arreterMinuteries();
        window.removeEventListener('pagehide', this.auDepart);
        window.removeEventListener('pageshow', this.auRetour);
        document.removeEventListener('visibilitychange', this.auChangementDeVisibilite);
    }

    // Bouton « Lancer la démo »
    async lancer() {
        this.boutonTarget.disabled = true;
        this.boutonTarget.setAttribute('aria-busy', 'true');
        this.statutTarget.textContent = 'Démarrage de votre démo, quelques secondes…';

        const controle = new AbortController();
        const delai = setTimeout(() => controle.abort(), 60000);
        try {
            const reponse = await fetch(this.startUrlValue, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: controle.signal,
            });
            const donnees = await reponse.json().catch(() => ({}));

            // L'élément a disparu pendant l'attente (changement de page) : on referme aussitôt
            if (!this.element.isConnected) {
                if (reponse.ok) {
                    navigator.sendBeacon(this.stopUrlValue);
                }
                return;
            }

            if (!reponse.ok) {
                this.statutTarget.textContent = this.messageErreur(reponse, donnees);
                return;
            }
            this.demarrer(donnees);
        } catch {
            if (this.element.isConnected) {
                this.statutTarget.textContent = 'La démo n\'a pas pu démarrer. Réessayez dans un instant.';
            }
        } finally {
            clearTimeout(delai);
            if (this.element.isConnected) {
                this.boutonTarget.disabled = false;
                this.boutonTarget.removeAttribute('aria-busy');
            }
        }
    }

    // Bouton « Terminer la démo »
    async terminer() {
        this.actif = false;
        this.arreterMinuteries();
        try {
            await fetch(this.stopUrlValue, { method: 'POST', credentials: 'same-origin', keepalive: true });
        } catch {
            // Sans importance : le serveur ferme de toute façon les démos sans signal
        }
        this.terminee('La démo est terminée. Vous pouvez en relancer une quand vous voulez.');
    }

    // Affiche la démo et démarre le compte à rebours et le signal de présence
    demarrer(donnees) {
        this.actif = true;
        this.fin = Date.now() + donnees.secondesRestantes * 1000;

        this.cadreTarget.src = donnees.url;
        this.lienTarget.href = donnees.url;
        this.lanceurTarget.hidden = true;
        this.visionneuseTarget.hidden = false;
        this.statutTarget.textContent = '';

        this.majCompteur();
        this.minuterieCompteur = setInterval(() => this.majCompteur(), 1000);
        this.minuterieBattement = setInterval(() => this.battement(), Math.max(5, donnees.intervalle) * 1000);
    }

    // Signal de présence : le serveur prolonge la démo, ou répond qu'elle est terminée
    async battement() {
        try {
            const reponse = await fetch(this.heartbeatUrlValue, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            if (reponse.status === 404) {
                this.terminee('Cette démo est terminée. Vous pouvez en relancer une.');
                return;
            }
            if (reponse.ok) {
                const donnees = await reponse.json();
                this.fin = Date.now() + donnees.secondesRestantes * 1000;
            }
        } catch {
            // Coupure réseau passagère : le prochain signal rattrapera
        }
    }

    majCompteur() {
        const restant = Math.max(0, Math.round((this.fin - Date.now()) / 1000));
        const minutes = String(Math.floor(restant / 60)).padStart(2, '0');
        const secondes = String(restant % 60).padStart(2, '0');
        this.compteurTarget.textContent = `${minutes}:${secondes}`;

        if (restant === 0) {
            this.terminee('La durée maximale de 45 minutes est atteinte. Vous pouvez relancer une démo.');
        }
    }

    // Le visiteur quitte la page : on prévient le serveur sans attendre la réponse
    quitter() {
        if (!this.actif) {
            return;
        }
        navigator.sendBeacon(this.stopUrlValue);
        this.actif = false;
        this.fermeAuDepart = true;
        this.arreterMinuteries();
    }

    // Retour à l'écran de lancement avec un message
    terminee(message) {
        this.actif = false;
        this.reinitialiser();
        this.statutTarget.textContent = message;
    }

    reinitialiser() {
        this.arreterMinuteries();
        this.cadreTarget.removeAttribute('src');
        this.visionneuseTarget.hidden = true;
        this.lanceurTarget.hidden = false;
        this.boutonTarget.disabled = false;
    }

    arreterMinuteries() {
        clearInterval(this.minuterieCompteur);
        clearInterval(this.minuterieBattement);
    }

    // Message adapté au refus du serveur, avec le délai d'attente quand il est connu
    messageErreur(reponse, donnees) {
        let message = donnees.message || 'La démo n\'a pas pu démarrer. Réessayez dans un instant.';
        const attente = Number(reponse.headers.get('Retry-After'));
        if (attente > 0) {
            message += ` (environ ${Math.max(1, Math.ceil(attente / 60))} min)`;
        }
        return message;
    }
}
