<?php

/**
 * Shared route initialization for REST controllers.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Controllers;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

abstract class AbstractRestController extends AbstractController
{
    protected const REST_NAMESPACE = 'foldsnap/v1';

    /**
     * Hide internal endpoint descriptions from users without Media Library access.
     *
     * @param array<string,array<mixed>> $endpoints Registered REST endpoints.
     *
     * @return array<string,array<mixed>>
     */
    public static function filterEndpointDiscovery(array $endpoints): array
    {
        if (current_user_can('upload_files')) {
            return $endpoints;
        }

        $prefix = '/' . self::REST_NAMESPACE;
        foreach ($endpoints as $route => &$handlers) {
            if ($route !== $prefix && !str_starts_with($route, $prefix . '/')) {
                continue;
            }
            foreach ($handlers as $key => &$handler) {
                if (is_int($key) && is_array($handler)) {
                    $handler['show_in_index'] = false;
                }
            }
            unset($handler);
        }
        unset($handlers);

        return $endpoints;
    }

    /**
     * Hide the internal namespace from both root and namespace discovery.
     *
     * @param WP_REST_Response $response REST discovery response.
     * @param WP_REST_Request  $request  REST discovery request.
     *
     * @return WP_REST_Response
     */
    public static function filterNamespaceDiscovery(WP_REST_Response $response, WP_REST_Request $request): WP_REST_Response
    {
        if (current_user_can('upload_files')) {
            return $response;
        }

        if ($request->get_param('namespace') === self::REST_NAMESPACE) {
            return rest_convert_error_to_response(new WP_Error(
                'rest_no_route',
                __('No route was found matching the URL and request method.', 'foldsnap'),
                ['status' => 404]
            ));
        }

        $data = $response->get_data();
        if (is_array($data) && isset($data['namespaces']) && is_array($data['namespaces'])) {
            $data['namespaces'] = array_values(array_filter(
                $data['namespaces'],
                static fn (mixed $namespace): bool => self::REST_NAMESPACE !== $namespace
            ));
            $response->set_data($data);
        }

        return $response;
    }

    /**
     * Register routes when selected by the manager during REST initialization.
     *
     * @return void
     */
    final protected function registerHooks(): void
    {
        $this->registerRoutes();
    }

    /**
     * Register this controller's routes, callbacks, and permissions.
     *
     * @return void
     */
    abstract public function registerRoutes(): void;
}
