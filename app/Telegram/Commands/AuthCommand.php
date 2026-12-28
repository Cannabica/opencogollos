<?php

namespace App\Telegram\Commands;

use Telegram\Bot\Commands\Command;
use App\Services\TenantTokenService;
use App\Services\TelegramLogger;
use App\Models\Tenant;
use Illuminate\Support\Facades\Log;
use Throwable;

class AuthCommand extends Command
{
    protected string $name = 'auth';
    protected string $pattern = '{token}';
    protected string $description = 'Autentica al usuario con un token de tenant';

    public function handle()
    {
        try {
            $token = trim((string) $this->argument('token'));
            TelegramLogger::activity('auth_execution', [
                'update_id' => $this->getUpdate()?->getUpdateId(),
                'user_id' => $this->getUpdate()?->getMessage()?->getFrom()?->getId(),
                'token' => substr($token, 0, 4) . '...'
            ]);

            if (empty($token)) {
                $this->replyWithMessage([
                    'text' => '❌ No se recibió token. Por favor usa: /auth TOKEN',
                    'parse_mode' => 'Markdown'
                ]);
                return;
            }

            $tokenData = app(TenantTokenService::class)->getTenantIdFromToken($token);
            if (!$tokenData) {
                // No se repite el token recibido: es un secreto y no tiene que quedar escrito
                // en el historial del chat (además podía romper el Markdown).
                $this->replyWithMessage([
                    'text' => '❌ Token inválido. Verificá el token e intentá nuevamente.',
                ]);
                return;
            }
            $tenant = Tenant::find($tokenData['tenant_id']);

            if (!$tenant || !$tenant->active) {
                $this->replyWithMessage([
                    'text' => "❌ La cuenta del tenant *" . ($tenant->name ?? 'desconocido') . "* se encuentra inactiva o no existe. Por favor contacta al administrador.",
                    'parse_mode' => 'Markdown'
                ]);
                return;
            }

            $telegramUserId = $this->getUpdate()->getMessage()->getFrom()->getId();
            $existingAssociation = \App\Models\TelegramUserTenant::where('telegram_user_id', $telegramUserId)->first();

            if ($existingAssociation && $existingAssociation->tenant_id != $tenant->id) {
                $this->replyWithMessage([
                    'text' => "⚠️ Ya estás asociado al tenant *{$existingAssociation->tenant->name}*. Tu asociación será actualizada al tenant *{$tenant->name}*.",
                    'parse_mode' => 'Markdown'
                ]);
            }

            $this->saveUserTenantAssociation($telegramUserId, $tenant->id, $tokenData['expires_at']);

            $this->replyWithMessage([
                'text' => "✅ Autenticado correctamente con el tenant *{$tenant->name}*\n\n👤 Usuario: *{$this->getUpdate()->getMessage()->getFrom()->getFirstName()}* (ID: `{$this->getUpdate()->getMessage()->getFrom()->getId()}`)\n\n📅 El token expira el: *" . \App\Support\TelegramDate::format($tokenData['expires_at']) . "*",
                'parse_mode' => 'Markdown'
            ]);

        } catch (Throwable $e) {
            $this->logError($e);
            $this->replyWithMessage([
                'text' => '⚠️ Ocurrió un error inesperado. Por favor intenta nuevamente.',
                'parse_mode' => 'Markdown'
            ]);
        }
    }

    protected function saveUserTenantAssociation($telegramUserId, $tenantId, $expiresAt)
    {
        try {
            Log::info('Saving user-tenant association', [
                'telegram_user_id' => $telegramUserId,
                'tenant_id' => $tenantId,
                'expires_at' => $expiresAt
            ]);
            $username = $this->getUpdate()->getMessage()->getFrom()->getUsername();
            
            return \App\Models\TelegramUserTenant::updateOrCreate(
                ['telegram_user_id' => $telegramUserId],
                [
                    'tenant_id' => $tenantId,
                    'telegram_username' => $username,
                    'expires_at' => $expiresAt
                ]
            );
        } catch (Throwable $e) {
            $this->logError($e, 'Failed to save user-tenant association');
            throw $e;
        }
    }

    protected function logError(Throwable $e, string $context = null): void
    {
        Log::error($context ?? 'AuthCommand error', [
            'error' => $e->getMessage(),
            'exception' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'update_id' => $this->getUpdate()?->getUpdateId(),
            'command' => $this->getName(),
            'user_id' => $this->getUpdate()?->getMessage()?->getFrom()?->getId(),
            'trace' => config('app.debug') ? $e->getTraceAsString() : null,
        ]);
    }
}
