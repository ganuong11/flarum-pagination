<?php

/*
 * This file is part of foskym/flarum-pagination.
 *
 * Copyright (c) 2024 FoskyM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoskyM\Pagination\Api;

use FoskyM\Pagination\Cache\TagCache;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Laminas\Diactoros\Response\JsonResponse;

class CacheTagsMiddleware implements MiddlewareInterface
{
    protected $tagCache;
    
    public function __construct(TagCache $tagCache)
    {
        $this->tagCache = $tagCache;
    }
    
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $uri = $request->getUri();
        $path = $uri->getPath();
        
        // Only cache GET requests to /api/tags endpoint
        if ($request->getMethod() !== 'GET' || !preg_match('#^/api/tags/?$#', $path)) {
            return $handler->handle($request);
        }
        
        $queryParams = $request->getQueryParams();
        
        // Create cache key from query parameters
        $cacheParams = [
            'include' => $queryParams['include'] ?? '',
            'filter' => $queryParams['filter'] ?? [],
            'sort' => $queryParams['sort'] ?? '',
        ];
        
        // Try to get cached response
        $cachedData = $this->tagCache->get($cacheParams, function () use ($handler, $request) {
            // No cache or expired, let the request through
            $response = $handler->handle($request);
            
            // Only cache successful JSON responses
            if ($response->getStatusCode() === 200) {
                $body = (string) $response->getBody();
                $data = json_decode($body, true);
                
                if (json_last_error() === JSON_ERROR_NONE) {
                    return $data;
                }
            }
            
            return null;
        });
        
        // If we got cached data, return it
        if ($cachedData !== null) {
            return new JsonResponse($cachedData, 200, [
                'X-Cache' => 'HIT',
                'X-Cache-Age' => (string) $this->tagCache->getAge($cacheParams),
            ]);
        }
        
        // Otherwise, pass through and add cache headers
        $response = $handler->handle($request);
        
        if ($response->getStatusCode() === 200) {
            $response = $response->withHeader('X-Cache', 'MISS');
        }
        
        return $response;
    }
}
