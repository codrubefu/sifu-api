<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Every HTTP call starts with fresh auth guards, as a new PHP-FPM request would in
     * production. Without this, Auth::setUser() from an earlier request in the same
     * test stays on the guard and hides authentication-order bugs (SEC-001).
     *
     * {@inheritdoc}
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app['auth']->forgetGuards();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }
}
