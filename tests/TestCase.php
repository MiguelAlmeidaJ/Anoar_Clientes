<?php
namespace Tests;

abstract class TestCase extends \Illuminate\Foundation\Testing\TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Os testes HTTP não dependem de assets compilados; o build tem etapa própria.
        $this->withoutVite();
    }
}
