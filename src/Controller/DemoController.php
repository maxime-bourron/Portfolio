<?php

namespace App\Controller;

use App\Repository\ProjetRepository;
use App\Service\DemoClient;
use App\Service\DemoException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Démos en direct des projets : lancement, maintien en vie et arrêt.
 * Appelé par demo_controller.js ; la démo du visiteur est retrouvée grâce à sa session,
 * le navigateur n'envoie jamais d'identifiant de démo.
 */
#[Route('/demos/{app}', requirements: ['app' => '[a-z][a-z0-9]{1,15}'], methods: ['POST'])]
final class DemoController extends AbstractController
{
    private const CLE_SESSION = 'demo';

    #[Route('/start', name: 'app_demo_start')]
    public function start(string $app, Request $request, ProjetRepository $projetRepository, DemoClient $demo): Response
    {
        if (!$this->memeOrigine($request)) {
            return $this->erreur(403, 'Requête refusée.');
        }
        if (!$projetRepository->findOneBy(['demoApp' => $app])) {
            return $this->erreur(404, 'Démo inconnue.');
        }

        // Une session existe seulement pour les visiteurs qui lancent une démo
        $session = $request->getSession();
        $session->start();
        $visiteur = hash('sha256', $session->getId());

        try {
            $instance = $demo->start($app, $visiteur, $request->getClientIp() ?? '0.0.0.0');
        } catch (DemoException $e) {
            return $this->erreurDemo($e);
        }

        $session->set(self::CLE_SESSION, ['id' => $instance['id'], 'app' => $app]);

        return $this->json([
            'url' => $instance['url'],
            'secondesRestantes' => max(0, (int) $instance['ends_at'] - time()),
            'intervalle' => (int) $instance['heartbeat_interval'],
        ]);
    }

    #[Route('/heartbeat', name: 'app_demo_heartbeat')]
    public function heartbeat(string $app, Request $request, DemoClient $demo): Response
    {
        if (!$this->memeOrigine($request)) {
            return $this->erreur(403, 'Requête refusée.');
        }
        $id = $this->idEnCours($request, $app);
        if ($id === null) {
            return $this->erreur(404, 'Cette démo est terminée.');
        }

        try {
            $instance = $demo->heartbeat($id);
        } catch (DemoException $e) {
            if ($e->status === 404) {
                $request->getSession()->remove(self::CLE_SESSION);
            }

            return $this->erreurDemo($e);
        }

        return $this->json(['secondesRestantes' => max(0, (int) $instance['ends_at'] - time())]);
    }

    #[Route('/stop', name: 'app_demo_stop')]
    public function stop(string $app, Request $request, DemoClient $demo): Response
    {
        if (!$this->memeOrigine($request)) {
            return $this->erreur(403, 'Requête refusée.');
        }
        $id = $this->idEnCours($request, $app);
        if ($id !== null) {
            try {
                $demo->stop($id);
            } catch (DemoException) {
                // Rien à faire : l'orchestrateur supprime de toute façon les démos sans signal
            }
            $request->getSession()->remove(self::CLE_SESSION);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** Identifiant de la démo en cours du visiteur, sans jamais créer de session. */
    private function idEnCours(Request $request, string $app): ?string
    {
        if (!$request->hasPreviousSession()) {
            return null;
        }
        $demo = $request->getSession()->get(self::CLE_SESSION);

        return (is_array($demo) && ($demo['app'] ?? null) === $app) ? $demo['id'] : null;
    }

    /** Protection CSRF : seules les requêtes envoyées par une page du site sont acceptées. */
    private function memeOrigine(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');
        if ($site !== null) {
            return $site === 'same-origin';
        }
        $origine = $request->headers->get('Origin');

        return $origine !== null && $origine === $request->getSchemeAndHttpHost();
    }

    private function erreurDemo(DemoException $e): JsonResponse
    {
        $message = match ($e->codeErreur) {
            'full' => 'Toutes les places de démo sont occupées. Réessayez dans quelques minutes.',
            'rate_limited', 'too_many_active' => 'Vous avez lancé beaucoup de démos récemment. Réessayez un peu plus tard.',
            'other_app_running' => 'Une autre démo est déjà en cours dans ce navigateur.',
            'gone' => 'Cette démo est terminée.',
            'create_failed' => 'La démo n\'a pas pu démarrer. Réessayez dans un instant.',
            default => 'Le service de démonstration est momentanément indisponible.',
        };
        $statut = in_array($e->status, [404, 409, 429, 503], true) ? $e->status : 502;
        $reponse = $this->erreur($statut, $message);
        if ($e->retryAfter !== null) {
            $reponse->headers->set('Retry-After', (string) $e->retryAfter);
        }

        return $reponse;
    }

    private function erreur(int $statut, string $message): JsonResponse
    {
        $reponse = new JsonResponse(['message' => $message], $statut);
        $reponse->headers->set('Cache-Control', 'no-store');

        return $reponse;
    }
}
