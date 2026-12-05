<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App\Controller;

use Artigo\Session\EventListener\RealtimeSessionListener;
use Artigo\Session\RealtimeSession;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * The pages of the test application. Each answers plain text or a bare form,
 * so a test reads it without a template engine.
 */
final class AppController
{
    public function __construct(
        private readonly Security $security,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/login', name: 'login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authentication): Response
    {
        $error = $authentication->getLastAuthenticationError();

        return new Response(\sprintf(
            "<form method=\"post\" action=\"/login\">\n<input name=\"_username\" value=\"%s\">\n<input name=\"_password\" type=\"password\">\n<input name=\"_csrf_token\" value=\"%s\">\n<button>Sign in</button>\n</form>\nlast username: %s\nerror: %s\n",
            htmlspecialchars($authentication->getLastUsername()),
            htmlspecialchars($this->csrf->getToken('authenticate')->getValue()),
            htmlspecialchars($authentication->getLastUsername()),
            null === $error ? 'none' : htmlspecialchars(self::message($error)),
        ));
    }

    #[Route('/logout', name: 'logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('The firewall answers this route.');
    }

    #[Route('/home', methods: ['GET'])]
    public function home(): Response
    {
        return new Response('user: '.($this->security->getUser()?->getUserIdentifier() ?? 'anonymous'));
    }

    #[Route('/private', methods: ['GET'])]
    public function private(): Response
    {
        return new Response('secret of '.$this->security->getUser()?->getUserIdentifier());
    }

    #[Route('/public', methods: ['GET'])]
    public function public(): Response
    {
        return (new Response('public'))->setPublic()->setMaxAge(60);
    }

    #[Route('/eager/page', methods: ['GET'])]
    public function eager(): Response
    {
        return (new Response('eager'))->setPublic()->setMaxAge(60);
    }

    #[Route('/session/read', methods: ['GET'])]
    public function read(Request $request): Response
    {
        return (new Response('seen: '.json_encode($request->getSession()->get('seen'))))->setPublic()->setMaxAge(60);
    }

    #[Route('/session/no-auto-cache', methods: ['GET'])]
    public function noAutoCache(Request $request): Response
    {
        $response = new Response('seen: '.json_encode($request->getSession()->get('seen')));
        $response->setPublic()->setMaxAge(60);
        $response->headers->set(RealtimeSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }

    /**
     * Sets the attribute ?name= to ?value=; a name the session refuses is
     * answered with the reason.
     */
    #[Route('/session/write', methods: ['GET'])]
    public function write(Request $request): Response
    {
        try {
            $request->getSession()->set($request->query->getString('name'), $request->query->getString('value'));
        } catch (\InvalidArgumentException $e) {
            return new Response('refused: '.$e->getMessage(), 400);
        }

        return new Response('written');
    }

    #[Route('/session/id', methods: ['GET'])]
    public function id(Request $request): Response
    {
        $session = $request->getSession();

        return new Response(json_encode([
            'id' => $session->getId(),
            'user' => $this->security->getUser()?->getUserIdentifier(),
            'note' => $session->get('note'),
        ], \JSON_THROW_ON_ERROR));
    }

    #[Route('/csrf', methods: ['GET'])]
    public function csrfToken(Request $request): Response
    {
        return new Response($this->csrf->getToken($request->query->getString('id'))->getValue());
    }

    #[Route('/csrf/check', methods: ['POST'])]
    public function csrfCheck(Request $request): Response
    {
        $token = new CsrfToken($request->request->getString('id'), $request->request->getString('token'));

        return new Response($this->csrf->isTokenValid($token) ? 'valid' : 'invalid');
    }

    #[Route('/newsletter', methods: ['GET'])]
    public function newsletter(): Response
    {
        $token = $this->csrf->getToken('newsletter')->getValue();

        return (new Response('<input name="_token" value="'.htmlspecialchars($token).'">'))->setPublic()->setMaxAge(60);
    }

    /**
     * Adds ?message=, or with ?count= that many numbered ones, one by one.
     */
    #[Route('/flash/add', methods: ['GET'])]
    public function addFlash(Request $request): RedirectResponse
    {
        $session = $request->getSession();
        \assert($session instanceof RealtimeSession);
        $message = $request->query->getString('message');
        $count = $request->query->getInt('count');

        if (0 === $count) {
            $session->getFlashBag()->add('notice', $message);
        }

        for ($i = 1; $i <= $count; ++$i) {
            $session->getFlashBag()->add('notice', $message.'-'.$i);
        }

        return new RedirectResponse('/flash/show');
    }

    #[Route('/flash/show', methods: ['GET'])]
    public function showFlashes(Request $request): Response
    {
        $session = $request->getSession();
        \assert($session instanceof RealtimeSession);

        return new Response(json_encode($session->getFlashBag()->get('notice'), \JSON_THROW_ON_ERROR));
    }

    #[Route('/stateless', methods: ['GET'], defaults: ['_stateless' => true])]
    public function stateless(Request $request): Response
    {
        return new Response('seen: '.json_encode($request->getSession()->get('seen')));
    }

    #[Route('/api/whoami', methods: ['GET'])]
    public function apiWhoami(): Response
    {
        return new Response('api user: '.$this->security->getUser()?->getUserIdentifier());
    }

    #[Route('/counter/increment', methods: ['POST'])]
    public function increment(Request $request): Response
    {
        $session = $request->getSession();
        \assert($session instanceof RealtimeSession);

        // a read, a pause and a write, under the value's lock
        $value = $session->update('counter', static function (mixed $counter): int {
            usleep(2_000);

            return (\is_int($counter) ? $counter : 0) + 1;
        });

        return new Response('counter: '.json_encode($value));
    }

    #[Route('/counter', methods: ['GET'])]
    public function counter(Request $request): Response
    {
        return new Response('counter: '.json_encode($request->getSession()->get('counter')));
    }

    /**
     * Holds the lock of "item" for ?ms= milliseconds, then writes it; answers
     * when the write began.
     */
    #[Route('/locked/hold', methods: ['GET'])]
    public function hold(Request $request): Response
    {
        $session = $request->getSession();
        \assert($session instanceof RealtimeSession);
        $before = $session->getLocked('item');
        usleep($request->query->getInt('ms') * 1_000);
        $writingAt = microtime(true);
        $session->set('item', (\is_string($before) ? $before : '').'held;');

        return new Response(json_encode(['writingAt' => $writingAt], \JSON_THROW_ON_ERROR));
    }

    #[Route('/locked/update', methods: ['GET'])]
    public function updateItem(Request $request): Response
    {
        $session = $request->getSession();
        \assert($session instanceof RealtimeSession);
        $value = $session->update('item', static fn (mixed $item): string => (\is_string($item) ? $item : '').'updated;');

        return new Response(json_encode(['value' => $value, 'at' => microtime(true)], \JSON_THROW_ON_ERROR));
    }

    /**
     * Writes a note; a listener takes a lock after the response went out.
     */
    #[Route('/terminate-lock', methods: ['GET'], defaults: ['_lock_on_terminate' => true])]
    public function terminateLock(Request $request): Response
    {
        $request->getSession()->set('note', $request->query->getString('note'));

        return new Response('noted');
    }

    /**
     * The error's message key with its message data in place, as a
     * translator would put it.
     */
    private static function message(AuthenticationException $error): string
    {
        $data = [];

        foreach ($error->getMessageData() as $placeholder => $value) {
            $data[(string) $placeholder] = \is_scalar($value) || null === $value ? (string) $value : get_debug_type($value);
        }

        return strtr($error->getMessageKey(), $data);
    }
}
