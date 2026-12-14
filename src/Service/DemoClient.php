<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Parle à l'orchestrateur de démos (conteneur demo-orchestrator).
 * Les démos sont désactivées tant que ORCH_SECRET est vide (cas du poste de développement).
 */
final class DemoClient
{
    public function __construct(
        private readonly HttpClientInterface $http,
        #[Autowire(env: 'ORCH_URL')]
        private readonly string $url,
        #[Autowire(env: 'ORCH_SECRET')]
        private readonly string $secret,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->url !== '' && $this->secret !== '';
    }

    /**
     * Crée la démo du visiteur, ou renvoie celle qu'il a déjà.
     *
     * @return array<string, mixed> id, url, ends_at, heartbeat_interval, reused...
     */
    public function start(string $app, string $visitor, string $ip): array
    {
        // La création demande quelques secondes (base de données + démarrage de l'application)
        return $this->call('POST', '/instances', ['app' => $app, 'visitor' => $visitor, 'ip' => $ip], 45);
    }

    /**
     * Prolonge la démo : lève une DemoException 404 si elle est terminée.
     *
     * @return array<string, mixed>
     */
    public function heartbeat(string $id): array
    {
        return $this->call('POST', '/instances/' . $id . '/heartbeat', null, 5);
    }

    public function stop(string $id): void
    {
        $this->call('DELETE', '/instances/' . $id, null, 10);
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, ?array $json, int $timeout): array
    {
        if (!$this->isEnabled()) {
            throw new DemoException(503, 'disabled', 'Les démos ne sont pas activées sur ce serveur.');
        }

        $options = [
            'headers' => ['X-Orchestrator-Secret' => $this->secret],
            'timeout' => $timeout,
            'max_duration' => $timeout + 5,
        ];
        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            $response = $this->http->request($method, rtrim($this->url, '/') . $path, $options);
            $status = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (ExceptionInterface) {
            // Orchestrateur arrêté, injoignable ou réponse illisible
            throw new DemoException(503, 'unavailable', 'Le service de démonstration est momentanément indisponible.');
        }

        if ($status >= 400) {
            $retry = isset($data['retry_after']) ? (int) $data['retry_after'] : null;
            throw new DemoException($status, (string) ($data['error'] ?? 'error'), (string) ($data['message'] ?? ''), $retry);
        }

        return $data;
    }
}
