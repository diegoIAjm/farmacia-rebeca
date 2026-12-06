<?php

namespace App\Providers;

use App\Models\Auditoria;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        $this->registrarAuditoriaDeSesiones();
    }

    /**
     * Deja en la auditoría cada inicio y cierre de sesión, y los intentos fallidos.
     */
    private function registrarAuditoriaDeSesiones(): void
    {
        Event::listen(function (Login $event): void {
            if ($event->user instanceof User) {
                Auditoria::registrar('INICIAR_SESION', 'Inició sesión.', $event->user, user: $event->user);
            }
        });

        Event::listen(function (Logout $event): void {
            if ($event->user instanceof User) {
                Auditoria::registrar('CERRAR_SESION', 'Cerró sesión.', $event->user, user: $event->user);
            }
        });

        Event::listen(function (Failed $event): void {
            $username = (string) ($event->credentials['username'] ?? '');

            Auditoria::registrar(
                accion: 'INTENTO_SESION_FALLIDO',
                descripcion: "Intento de inicio de sesión fallido con el usuario «{$username}».",
                entidad: $event->user instanceof User ? $event->user : null,
                userNombre: $username,
                user: null,
            );
        });
    }
}
