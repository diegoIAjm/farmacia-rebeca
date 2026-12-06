<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Base exclusiva de pruebas. RefreshDatabase la vacía, por eso nunca debe ser la base habitual.
     */
    private const BASE_DE_PRUEBAS = '/^rebeca_fase2_pruebas$/D';

    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $conexion = $app['config']->get('database.default');
        $base = (string) $app['config']->get("database.connections.{$conexion}.database");

        if ($conexion !== 'pgsql' || ! preg_match(self::BASE_DE_PRUEBAS, $base)) {
            throw new RuntimeException("Pruebas detenidas: la conexión «{$conexion}» apunta a «{$base}», que no es la base exclusiva de pruebas.");
        }

        return $app;
    }
}
