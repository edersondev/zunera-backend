<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Data\Access\AccessContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ConfirmAccountActivationRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\RequestPasswordRecoveryRequest;
use App\Http\Requests\Auth\ResendAccountActivationRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Resources\Auth\AuthenticatedSessionResource;
use App\Services\Authentication\AccountActivationService;
use App\Services\Authentication\AuthenticationService;
use App\Services\Authentication\PasswordRecoveryService;
use App\Services\Authentication\PasswordResetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

final class AuthController extends Controller
{
    public function register(RegisterRequest $request, AuthenticationService $auth): JsonResponse
    {
        $auth->register($request->toData(), $request, $this->accessContext($request));

        return response()->json([
            'message' => __('auth.activation_pending'),
            'activation_required' => true,
        ], Response::HTTP_CREATED);
    }

    public function confirmActivation(ConfirmAccountActivationRequest $request, AccountActivationService $activation): JsonResponse
    {
        $activation->confirm((string) $request->validated('email'), (string) $request->validated('token'));

        return response()->json(['message' => __('auth.activation_complete')]);
    }

    public function resendActivation(ResendAccountActivationRequest $request, AccountActivationService $activation): JsonResponse
    {
        $activation->resend(
            (string) $request->validated('email'),
            (string) $request->ip(),
            app()->getLocale(),
            $this->accessContext($request)->queuedLinkOrigin(),
        );

        return response()->json(['message' => __('auth.activation_sent')], Response::HTTP_ACCEPTED);
    }

    public function login(LoginRequest $request, AuthenticationService $auth): JsonResponse
    {
        return (new AuthenticatedSessionResource($auth->login($request->toData(), $request)))->response();
    }

    public function session(Request $request, AuthenticationService $auth): JsonResponse
    {
        return (new AuthenticatedSessionResource($auth->current($request)))->response();
    }

    public function continue(Request $request, AuthenticationService $auth): JsonResponse
    {
        $session = $auth->continue($request);

        return response()->json([
            'idle_expires_at' => $session['idle_expires_at']->toIso8601String(),
            'absolute_expires_at' => $session['absolute_expires_at']->toIso8601String(),
        ]);
    }

    public function logout(Request $request, AuthenticationService $auth): JsonResponse
    {
        $auth->logout($request);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    public function requestRecovery(RequestPasswordRecoveryRequest $request, PasswordRecoveryService $service): JsonResponse
    {
        $service->request($request->toData(), $this->accessContext($request)->queuedLinkOrigin());

        return response()->json(['message' => __('auth.recovery_sent')], Response::HTTP_ACCEPTED);
    }

    public function resetPassword(ResetPasswordRequest $request, PasswordResetService $service): JsonResponse
    {
        $service->reset($request->toData());

        return response()->json(['message' => __('auth.password_changed')]);
    }

    private function accessContext(Request $request): AccessContext
    {
        $context = $request->attributes->get(AccessContext::class);
        if (! $context instanceof AccessContext) {
            throw new LogicException('Validated access context is required for authentication mail.');
        }

        return $context;
    }
}
