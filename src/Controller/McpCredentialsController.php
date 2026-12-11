<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\McpCredentialManager;
use App\Security\McpIdentityUnavailableException;
use App\Security\McpTransportSecurity;
use App\Utils\Utils;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class McpCredentialsController extends AbstractController
{
    public function __construct(
        private readonly McpCredentialManager $manager,
        private readonly Connection $connection,
        private readonly bool $enabled,
    ) {
    }

    #[Route('/profile/mcp', name: 'mcp_credentials', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        if (!$this->enabled || !McpTransportSecurity::isAllowed($request)) {
            throw $this->createNotFoundException();
        }
        $user = $this->getUser();
        if ($user === null) {
            throw $this->createAccessDeniedException();
        }
        $secret = null;
        $error = null;
        $canManage = true;
        try {
            $credentials = $this->manager->list($user);
        } catch (McpIdentityUnavailableException $exception) {
            $credentials = [];
            $canManage = false;
            $error = $exception->getMessage();
        }
        if ($request->isMethod('POST')) {
            if (!$canManage) {
                throw $this->createAccessDeniedException();
            }
            $token = $request->request->get('_token');
            if (!is_string($token) || !$this->isCsrfTokenValid('mcp_credentials', $token)) {
                throw $this->createAccessDeniedException();
            }
            $action = $request->request->get('action');
            if ($action === 'revoke') {
                $id = $request->request->get('id');
                if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)) {
                    throw $this->createNotFoundException();
                }
                $this->manager->revoke($user, $id);

                return $this->redirectToRoute('mcp_credentials');
            }
            if ($action === 'create') {
                $label = $request->request->get('label');
                $rawSites = $request->request->all('sites');
                $sites = [];
                foreach ($rawSites as $site) {
                    if (!is_string($site)) {
                        throw $this->createAccessDeniedException();
                    }
                    $sites[] = $site;
                }
                $additional = $request->request->get('additional_sites');
                if (is_string($additional) && strlen($additional) <= 8192) {
                    foreach (preg_split('/\R/', $additional) ?: [] as $site) {
                        $site = trim($site);
                        if ($site !== '') {
                            $sites[] = $site;
                        }
                    }
                } elseif ($additional !== null) {
                    throw $this->createAccessDeniedException();
                }
                try {
                    $secret = $this->manager->issue($user, is_string($label) ? $label : '', $sites);
                    $credentials = $this->manager->list($user);
                } catch (\InvalidArgumentException|\LogicException $exception) {
                    $error = $exception->getMessage();
                }
            }
        }
        $sites = [];
        foreach ($this->connection->fetchFirstColumn('SELECT DISTINCT server_name FROM request WHERE server_name IS NOT NULL AND server_name != \'\' LIMIT 1000') as $site) {
            if (is_string($site) && $site !== '' && Utils::userCanAccessServer($user, $site)) {
                $sites[] = $site;
            }
        }
        sort($sites);
        $response = $this->render('security/mcp_credentials.html.twig', [
            'menu' => [],
            'sites' => $sites,
            'credentials' => $credentials,
            'can_manage' => $canManage,
            'secret' => $secret,
            'error' => $error,
            'endpoint' => $this->generateUrl('_mcp_endpoint_pinboard', [], \Symfony\Component\Routing\Generator\UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
