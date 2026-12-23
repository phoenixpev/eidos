<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Eidos\Forms\Access\FormAccess;
use Eidos\Forms\Access\InvitationAccessGate;
use Eidos\Forms\Access\InvitationManager;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class HandleFormInvitation
{
    /**
     * @var list<string>
     */
    private const array STRIPPED_QUERY_PARAMS = ['invite', 'signature', 'expires'];

    public function __construct(
        private readonly ?InvitationManager $invitations = null,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    /**
     * Handle a signed invitation landing URL, storing the grant and redirecting 303 to strip query params.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $formClassOrKey): Response
    {
        if (! $request->query->has('invite')) {
            return $next($request);
        }

        $formKey = $this->resolveFormKey($formClassOrKey);
        $tenantId = ($this->tenantContext ?? new TenantContext)->resolveNormalized($request, enforceStrict: false);

        if (! $request->hasValidSignature()) {
            return $this->handleFailure($request, $next, $formKey, $tenantId, 'invitation_invalid');
        }

        $plainToken = $request->query('invite');
        if (! is_string($plainToken) || trim($plainToken) === '') {
            return $this->handleFailure($request, $next, $formKey, $tenantId, 'invitation_invalid');
        }

        $manager = $this->invitations ?? new InvitationManager;
        $invitation = $manager->findByToken(trim($plainToken), $formKey, $tenantId);
        if ($invitation === null) {
            return $this->handleFailure($request, $next, $formKey, $tenantId, 'invitation_invalid');
        }

        $unavailableReason = $invitation->unavailableReason();
        if ($unavailableReason !== null) {
            return $this->handleFailure($request, $next, $formKey, $tenantId, $unavailableReason);
        }

        if ($request->hasSession()) {
            $request->session()->put(
                FormAccess::sessionGrantKey($formKey, InvitationAccessGate::GATE_KEY, $tenantId),
                [
                    'invitation_id' => $invitation->id,
                    'exp' => $invitation->expires_at?->getTimestamp(),
                ],
            );
            $request->session()->forget(FormAccess::invitationErrorKey($formKey, $tenantId));
        }

        $manager->markOpened($invitation);

        return $this->redirectWithoutToken($request);
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    private function handleFailure(
        Request $request,
        Closure $next,
        string $formKey,
        ?string $tenantId,
        string $reason,
    ): Response {
        $request->attributes->set('form_builder_invitation_error', $reason);

        if ($request->hasSession()) {
            $request->session()->flash(FormAccess::invitationErrorKey($formKey, $tenantId), $reason);

            return $this->redirectWithoutToken($request);
        }

        $response = $next($request);
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }

    private function redirectWithoutToken(Request $request): RedirectResponse
    {
        $query = $request->query();
        foreach (self::STRIPPED_QUERY_PARAMS as $param) {
            unset($query[$param]);
        }

        $url = $request->url();
        if ($query !== []) {
            $url .= '?'.http_build_query($query);
        }

        $response = new RedirectResponse($url, Response::HTTP_SEE_OTHER);
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }

    private function resolveFormKey(string $formClassOrKey): string
    {
        if (class_exists($formClassOrKey) && is_subclass_of($formClassOrKey, AbstractForm::class)) {
            $form = IlluminateContainer::getInstance()->make($formClassOrKey);
            if ($form instanceof AbstractForm) {
                return $form->id();
            }
        }

        return trim($formClassOrKey);
    }
}
