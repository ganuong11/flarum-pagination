import app from 'flarum/common/app';
import { override } from 'flarum/common/extend';
import DiscussionPage from 'flarum/forum/components/DiscussionPage';

export default function () {
  // Helper function to create cache key from actual API request params
  const createPostCacheKeyFromParams = (params) => {
    const key = {
      type: 'posts',
      filter: JSON.stringify(params.filter || {}),
      page: JSON.stringify(params.page || {})
    };
    
    return JSON.stringify(key);
  };

  // Intercept app.store.find to cache posts automatically
  if (!app.cache._postsInterceptorInstalled) {
    app.cache._postsInterceptorInstalled = true;
    app.cache._pendingRequests = new Map(); // Track pending requests by cache key
    const originalStoreFind = app.store.find.bind(app.store);
    
    app.store.find = function(type, ...args) {
      // Only intercept posts requests
      if (type !== 'posts' || !app.cache || !app.cache.posts) {
        return originalStoreFind(type, ...args);
      }
      
      // Determine params based on arguments
      // args[0] can be: array of IDs, single ID string, or params object
      // args[1] is params object when args[0] is ID(s)
      let params;
      if (Array.isArray(args[0])) {
        // app.store.find('posts', [id1, id2, ...], params)
        params = args[1] || {};
        params.filter = params.filter || {};
        params.filter.id = args[0];
      } else if (typeof args[0] === 'string' || typeof args[0] === 'number') {
        // app.store.find('posts', 'id', params)
        params = args[1] || {};
      } else if (typeof args[0] === 'object') {
        // app.store.find('posts', params)
        params = args[0];
      } else {
        params = {};
      }
      
      const cacheKey = createPostCacheKeyFromParams(params);
      
      // Debug logging (disable in production by checking app.forum.attribute)
      const debugMode = app.forum.attribute('debug') || false;
      
      if (debugMode) {
        console.log('[Cache API] Args:', args);
        console.log('[Cache API] Params:', params);
        console.log('[Cache API] Cache key:', cacheKey);
      }
      
      // Check if in cache
      if (app.cache.posts.has(cacheKey)) {
        if (debugMode) {
          console.log('[Cache API] ✓ HIT! Size:', app.cache.posts.size());
        }
        return Promise.resolve(app.cache.posts.get(cacheKey));
      }
      
      // Check if this request is already pending
      if (app.cache._pendingRequests.has(cacheKey)) {
        if (debugMode) {
          console.log('[Cache API] ⏳ Waiting for pending request');
        }
        return app.cache._pendingRequests.get(cacheKey);
      }
      
      if (debugMode) {
        console.log('[Cache API] ✗ MISS! Fetching from server');
      }
      
      // Create the request promise and store it
      const requestPromise = originalStoreFind(type, ...args).then((results) => {
        const debugMode = app.forum.attribute('debug') || false;
        
        if (debugMode) {
          console.log('[Cache API] ✓ Fetched, storing. Size:', app.cache.posts.size() + 1);
        }
        
        app.cache.posts.set(cacheKey, results);
        
        // Remove from pending requests
        app.cache._pendingRequests.delete(cacheKey);
        
        // Determine if this is a preload request
        const isPreloadRequest = app.cache._pendingRequests.has('__preloading__' + cacheKey);
        if (isPreloadRequest) {
          app.cache._pendingRequests.delete('__preloading__' + cacheKey);
          if (debugMode) {
            console.log('[Cache API] Preload request completed, no cascade');
          }
        } else {
          // Preload next batch only for non-preload requests (user-initiated)
          setTimeout(() => {
            preloadNextBatch(params, results);
          }, 100);
        }
        
        return results;
      }).catch((error) => {
        // Remove from pending requests on error
        app.cache._pendingRequests.delete(cacheKey);
        app.cache._pendingRequests.delete('__preloading__' + cacheKey);
        
        const debugMode = app.forum.attribute('debug') || false;
        if (debugMode) {
          console.log('[Cache API] ✗ Error:', error.message);
        }
        
        throw error;
      });
      
      // Store the pending request
      app.cache._pendingRequests.set(cacheKey, requestPromise);
      
      return requestPromise;
    };
  }

  // Helper function to preload the next batch of posts
  const preloadNextBatch = (currentParams, currentResults) => {
    const debugMode = app.forum.attribute('debug') || false;
    
    if (!app.cache || !app.cache.posts) {
      return;
    }

    // Get the current discussion from app
    const discussion = app.current?.data?.discussion;
    if (!discussion) {
      return;
    }

    const allPostIds = discussion.postIds();
    const totalPosts = allPostIds.length;
    
    // Determine what was just loaded based on params
    let loadedPostIds = [];
    
    if (currentParams.filter?.id) {
      loadedPostIds = Array.isArray(currentParams.filter.id) 
        ? currentParams.filter.id 
        : [currentParams.filter.id];
    } else if (currentParams.page?.near) {
      loadedPostIds = currentResults.map(post => post.id());
    } else if (currentParams.filter?.discussion) {
      loadedPostIds = currentResults.map(post => post.id());
    }
    
    if (loadedPostIds.length === 0) {
      return;
    }

    // Find the position of the last loaded post
    const lastLoadedId = String(loadedPostIds[loadedPostIds.length - 1]);
    const lastIndex = allPostIds.indexOf(lastLoadedId);
    
    if (lastIndex === -1) {
      return;
    }
    
    const postsPerPage = 20;
    const nextStartIndex = lastIndex + 1;
    const nextEndIndex = Math.min(nextStartIndex + postsPerPage, totalPosts);
    
    if (debugMode) {
      console.log('[Preload] Next batch: posts', nextStartIndex, '-', nextEndIndex, '/', totalPosts);
    }
    
    // Check if we're at the end - if so, try preloading backward instead
    if (nextStartIndex >= totalPosts) {
      const firstLoadedId = String(loadedPostIds[0]);
      const firstIndex = allPostIds.indexOf(firstLoadedId);
      const prevStartIndex = Math.max(0, firstIndex - postsPerPage);
      const prevEndIndex = firstIndex;
      
      if (prevStartIndex < firstIndex && prevStartIndex >= 0) {
        const prevPostIds = allPostIds.slice(prevStartIndex, prevEndIndex);
        if (debugMode) {
          console.log('[Preload] At end, backward preload:', prevStartIndex, '-', prevEndIndex);
        }
        preloadPostBatch(prevPostIds, 'backward-end');
      }
      return;
    }
    
    // Preload forward (next batch)
    if (nextStartIndex < totalPosts) {
      const nextPostIds = allPostIds.slice(nextStartIndex, nextEndIndex);
      preloadPostBatch(nextPostIds, 'forward');
    }
  };

  // Helper function to preload a batch of posts by IDs
  const preloadPostBatch = (postIds, direction) => {
    if (!postIds || postIds.length === 0) {
      return;
    }
    
    const debugMode = app.forum.attribute('debug') || false;
    
    const params = {
      include: ['user', 'discussion', 'editedUser', 'hiddenUser'].join(','),
      filter: { id: postIds }
    };
    
    const cacheKey = createPostCacheKeyFromParams(params);
    
    // Check if already cached
    if (app.cache.posts.has(cacheKey)) {
      if (debugMode) {
        console.log('[Preload]', direction, '- already cached');
      }
      return;
    }
    
    // Check if request is already pending
    if (app.cache._pendingRequests.has(cacheKey)) {
      if (debugMode) {
        console.log('[Preload]', direction, '- already pending');
      }
      return;
    }
    
    if (debugMode) {
      console.log('[Preload] →', direction, '- fetching', postIds.length, 'posts');
    }
    
    // Mark this as a preload request to prevent recursive preloading
    app.cache._pendingRequests.set('__preloading__' + cacheKey, true);
    
    // Fetch in background
    app.store.find('posts', postIds, { include: params.include })
      .then((results) => {
        if (debugMode) {
          console.log('[Preload] ✓', direction, '- cached. Total:', app.cache.posts.size());
        }
      })
      .catch((error) => {
        if (debugMode) {
          console.log('[Preload] ✗', direction, '- error:', error.message);
        }
      });
  };

  // Hook into DiscussionPage to trigger preload on initial load and monitor scroll
  override(DiscussionPage.prototype, 'show', function (original, discussion) {
    const result = original(discussion);
    const debugMode = app.forum.attribute('debug') || false;
    
    if (debugMode) {
      console.log('[Init] DiscussionPage loaded:', discussion.id());
    }
    
    // Trigger preload after initial discussion load
    if (discussion && this.stream) {
      setTimeout(() => {
        // Get the posts that are currently loaded in the stream
        const loadedPosts = this.stream.posts();
        
        if (loadedPosts && loadedPosts.length > 0) {
          if (debugMode) {
            console.log('[Init] Starting preload with', loadedPosts.length, 'initial posts');
          }
          
          // Create a pseudo params object to trigger preload
          const params = {
            filter: {
              id: loadedPosts.map(p => p.id())
            }
          };
          
          preloadNextBatch(params, loadedPosts);
        }
        
        // Monitor stream updates to preload ahead
        setupStreamMonitor(this.stream, discussion);
      }, 500);
    }
    
    return result;
  });

  // Throttle helper function
  const throttle = (func, wait) => {
    let timeout;
    let lastRan;
    return function(...args) {
      if (!lastRan) {
        func.apply(this, args);
        lastRan = Date.now();
      } else {
        clearTimeout(timeout);
        timeout = setTimeout(() => {
          if (Date.now() - lastRan >= wait) {
            func.apply(this, args);
            lastRan = Date.now();
          }
        }, wait - (Date.now() - lastRan));
      }
    };
  };

  // Check network conditions for adaptive preloading
  const getPreloadStrategy = () => {
    // Check if save-data mode is enabled
    if (navigator.connection?.saveData) {
      console.log('[Network] Save-data mode enabled, disabling preload');
      return { enabled: false, pages: 0 };
    }
    
    // Adaptive preloading based on connection type
    const effectiveType = navigator.connection?.effectiveType;
    
    if (effectiveType === '4g' || !effectiveType) {
      // Good connection: aggressive preloading
      return { enabled: true, pages: 2, threshold: 8 };
    } else if (effectiveType === '3g') {
      // Moderate connection: standard preloading
      return { enabled: true, pages: 1, threshold: 5 };
    } else {
      // Slow connection: minimal preloading
      return { enabled: true, pages: 1, threshold: 3 };
    }
  };

  // Monitor PostStream updates to preload ahead of user scrolling
  const setupStreamMonitor = (stream, discussion) => {
    if (!stream || !discussion || stream._preloadMonitorInstalled) {
      return;
    }
    
    stream._preloadMonitorInstalled = true;
    stream._lastPreloadCheck = null;
    stream._lastScrollPosition = 0;
    stream._scrollVelocity = 0;
    stream._lastScrollTime = Date.now();
    
    const debugMode = app.forum.attribute('debug') || false;
    if (debugMode) {
      console.log('[Stream] Monitor installed');
    }
    
    // Store original update method
    const originalUpdate = stream.update.bind(stream);
    
    // Throttled update handler (max once per 200ms)
    const throttledUpdateHandler = throttle(function() {
      const visibleRange = this.visibleRange();
      const loadedPosts = this.posts().filter(p => p);
      const loadedCount = loadedPosts.length;
      const allPostIds = discussion.postIds();
      const totalPosts = allPostIds.length;
      
      if (!visibleRange || loadedCount === 0) {
        return;
      }

      // Get preload strategy based on network conditions
      const strategy = getPreloadStrategy();
      if (!strategy.enabled) {
        return;
      }

      // Calculate scroll direction and velocity
      const currentScrollPos = visibleRange.start;
      const now = Date.now();
      const timeDelta = now - stream._lastScrollTime;
      const posDelta = currentScrollPos - stream._lastScrollPosition;
      
      if (timeDelta > 0) {
        stream._scrollVelocity = Math.abs(posDelta / timeDelta * 1000); // posts per second
      }
      
      const scrollingDown = posDelta > 0;
      const scrollingUp = posDelta < 0;
      const isFastScrolling = stream._scrollVelocity > 5; // More than 5 posts per second
      
      stream._lastScrollPosition = currentScrollPos;
      stream._lastScrollTime = now;
      
      const debugMode = app.forum.attribute('debug') || false;
      if (debugMode) {
        console.log('[Stream] View:', visibleRange.start + '-' + visibleRange.end, 
                    'Loaded:', loadedCount + '/' + totalPosts, 
                    'Vel:', stream._scrollVelocity.toFixed(1) + 'p/s',
                    scrollingDown ? '↓' : scrollingUp ? '↑' : '•');
      }
      
      // Forward preload: Near end of loaded posts
      const nearEndThreshold = strategy.threshold;
      if (visibleRange.end >= loadedCount - nearEndThreshold && loadedCount < totalPosts) {
        const lastCheckKey = `forward-${visibleRange.start}-${visibleRange.end}`;
        
        if (stream._lastPreloadCheck !== lastCheckKey) {
          stream._lastPreloadCheck = lastCheckKey;
          
          if (debugMode) {
            console.log('[Stream] → Forward preload trigger');
          }
          
          const params = {
            filter: { id: loadedPosts.map(p => p.id()) }
          };
          
          setTimeout(() => {
            preloadNextBatch(params, loadedPosts);
            
            // Aggressive preload for fast scrolling or good connection
            if (isFastScrolling || strategy.pages > 1) {
              if (debugMode) {
                console.log('[Stream] ⚡ Aggressive preload (fast scroll or good connection)');
              }
              setTimeout(() => {
                preloadNextBatch(params, loadedPosts);
              }, 300);
            }
          }, 50);
        }
      }
      
      // Backward preload: Near start and scrolling up
      if (scrollingUp && visibleRange.start <= nearEndThreshold && visibleRange.start > 0) {
        const lastCheckKey = `backward-${visibleRange.start}-${visibleRange.end}`;
        
        if (stream._lastPreloadCheck !== lastCheckKey) {
          stream._lastPreloadCheck = lastCheckKey;
          
          if (debugMode) {
            console.log('[Stream] ← Backward preload trigger');
          }
          
          const loadedPostIds = loadedPosts.map(p => p.id());
          const firstLoadedId = String(loadedPostIds[0]);
          const firstIndex = allPostIds.indexOf(firstLoadedId);
          
          if (firstIndex > 0) {
            const prevStartIndex = Math.max(0, firstIndex - 20);
            const prevPostIds = allPostIds.slice(prevStartIndex, firstIndex);
            
            if (prevPostIds.length > 0) {
              setTimeout(() => {
                preloadPostBatch(prevPostIds, 'backward-scroll');
              }, 50);
            }
          }
        }
      }
    }, 200);
    
    stream.update = function() {
      const result = originalUpdate();
      throttledUpdateHandler.call(this);
      return result;
    };
    
    // Cleanup on page leave
    const originalOnbeforeremove = stream.onbeforeremove;
    stream.onbeforeremove = function(vnode) {
      console.log('[Stream Monitor] Cleaning up stream monitor');
      stream._preloadMonitorInstalled = false;
      stream._lastPreloadCheck = null;
      stream._lastScrollPosition = 0;
      stream._scrollVelocity = 0;
      if (originalOnbeforeremove) {
        originalOnbeforeremove.call(this, vnode);
      }
    };
  };

}
