<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Models\User;
use App\Modules\Auth\Http\Requests\LoginRequest;
use App\Modules\Auth\Services\AuthService;
use App\Modules\Auth\Services\SessionContextService;
use App\Modules\Auth\Services\TenantHandoffService;
use App\Modules\Organizations\Services\OrganizationAccessService;
use App\Modules\Shared\Http\Responses\ApiResponse;
use App\Modules\Shared\Services\PublicFileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\Response;

final class AuthController
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly OrganizationAccessService $orgAccess,
        private readonly SessionContextService $sessionContext,
        private readonly TenantHandoffService $tenantHandoff,
        private readonly PublicFileService $publicFiles,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->authService->login(
            $request->string('email')->toString(),
            $request->string('password')->toString(),
        );

        $user = $this->sessionContext->ensureContext($result['user']);

        return ApiResponse::success([
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'user' => $this->userPayload($user),
        ], 'Inicio de sesión exitoso');
    }

    public function logout(Request $request): JsonResponse
    {
        $this->authService->logout($request->user());

        return ApiResponse::success(null, 'Sesión cerrada');
    }

    public function me(Request $request): JsonResponse
    {
        $actor = $request->user()->load(['persona']);
        $user = $this->sessionContext->ensureContext($actor);

        return ApiResponse::success($this->userPayload($user, $this->resolveImpersonator($actor)));
    }

    public function contextOptions(Request $request): JsonResponse
    {
        $user = $request->user();

        return ApiResponse::success([
            'requires_context' => $this->sessionContext->requiresSelection($user),
            'contexto' => $this->sessionContext->current($user),
            'options' => $this->sessionContext->options($user),
            'menu_options' => $this->sessionContext->menuOptions($user),
        ]);
    }

    public function issueHandoff(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organizacion_id' => ['nullable', 'integer', 'exists:organizacion,id'],
            'rol_id' => ['required', 'integer', 'exists:roles,id'],
        ]);

        if ($this->authService->impersonatorIdFromUser($request->user()) !== null) {
            throw ValidationException::withMessages([
                'contexto' => ['No puedes cambiar de club mientras estás en la cuenta de otra persona.'],
            ]);
        }

        $issued = $this->tenantHandoff->issue(
            $request->user(),
            isset($data['organizacion_id']) ? (int) $data['organizacion_id'] : null,
            (int) $data['rol_id'],
            $request,
        );

        return ApiResponse::success($issued, 'Listo para abrir el otro club');
    }

    public function consumeHandoff(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'min:20', 'max:80'],
        ]);

        $result = $this->tenantHandoff->consume($data['code'], $request);

        return ApiResponse::success([
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'user' => $this->userPayload($result['user']),
        ], 'Sesión abierta en este club');
    }

    public function setContext(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organizacion_id' => ['nullable', 'integer', 'exists:organizacion,id'],
            'rol_id' => ['required', 'integer', 'exists:roles,id'],
        ]);

        $actor = $request->user();
        $user = $this->sessionContext->setContext(
            $actor,
            isset($data['organizacion_id']) ? (int) $data['organizacion_id'] : null,
            (int) $data['rol_id'],
        );

        return ApiResponse::success(
            $this->userPayload($user, $this->resolveImpersonator($actor)),
            'Contexto de sesión actualizado'
        );
    }

    public function clearContext(Request $request): JsonResponse
    {
        $actor = $request->user();
        $user = $this->sessionContext->clearContext($actor);

        return ApiResponse::success(
            $this->userPayload($user, $this->resolveImpersonator($actor)),
            'Contexto de sesión limpiado'
        );
    }

    public function impersonate(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();
        $user->loadMissing('persona');

        if ($actor->id === $user->id) {
            abort(Response::HTTP_FORBIDDEN, 'No puedes entrar como tu mismo usuario.');
        }

        if (! $user->is_active) {
            abort(Response::HTTP_FORBIDDEN, 'La cuenta de este integrante está desactivada.');
        }

        abort_unless(
            $actor->can('impersonate', $user),
            Response::HTTP_FORBIDDEN,
            'No puedes entrar como este usuario.',
        );

        $result = $this->authService->impersonate($request->user(), $user);
        $target = $this->sessionContext->ensureContext($result['user']);

        return ApiResponse::success([
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'user' => $this->userPayload($target, $result['impersonator']),
        ], 'Sesión iniciada como el usuario seleccionado');
    }

    public function stopImpersonation(Request $request): JsonResponse
    {
        $result = $this->authService->stopImpersonation($request->user());
        $actor = $this->sessionContext->ensureContext($result['user']);

        return ApiResponse::success([
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'user' => $this->userPayload($actor),
        ], 'Volviste a tu usuario');
    }

    public function redirect(string $provider): RedirectResponse|JsonResponse
    {
        if (! in_array($provider, ['google', 'facebook'], true)) {
            return ApiResponse::error('Proveedor no soportado', Response::HTTP_BAD_REQUEST);
        }

        return Socialite::driver($provider)->stateless()->redirect();
    }

    public function callback(string $provider): RedirectResponse|JsonResponse
    {
        if (! in_array($provider, ['google', 'facebook'], true)) {
            return ApiResponse::error('Proveedor no soportado', Response::HTTP_BAD_REQUEST);
        }

        $socialUser = Socialite::driver($provider)->stateless()->user();
        $result = $this->authService->loginWithSocial($provider, $socialUser);

        $front = rtrim(config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:5174')), '/');
        $token = urlencode($result['token']);

        return redirect()->away("{$front}/auth/callback?token={$token}");
    }

    private function userPayload(User $user, ?User $impersonator = null): array
    {
        $resolved = $impersonator ?? $this->resolveImpersonator($user);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'avatar_url' => $this->publicFileUrl($user->avatar_url),
            'is_active' => $user->is_active,
            'is_super' => $user->isSuperAdmin(),
            'is_admin' => (bool) $user->is_admin,
            'persona_id' => $user->persona_id,
            'roles' => $user->roleNames(),
            'permissions' => $user->permissionNames(),
            'organizaciones' => $this->orgAccess->sessionOrganizaciones($user),
            'organizacion_ids' => $this->orgAccess->accessibleOrganizationIds($user),
            'contexto' => $this->sessionContext->current($user),
            'requires_context' => $this->sessionContext->requiresSelection($user),
            'context_options' => $this->sessionContext->options($user),
            'menu_options' => $this->sessionContext->menuOptions($user),
            'impersonated' => $resolved !== null,
            'impersonator' => $resolved ? [
                'id' => $resolved->id,
                'name' => $resolved->name,
                'email' => $resolved->email,
                'avatar_url' => $this->publicFileUrl($resolved->avatar_url),
            ] : null,
        ];
    }

    private function resolveImpersonator(User $user): ?User
    {
        $id = $this->authService->impersonatorIdFromUser($user);

        return $id ? User::query()->find($id) : null;
    }

    private function publicFileUrl(?string $value): ?string
    {
        return $this->publicFiles->url($value);
    }
}
