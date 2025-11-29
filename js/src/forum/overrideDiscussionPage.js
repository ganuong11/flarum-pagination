import app from 'flarum/common/app';
import { extend, override } from 'flarum/common/extend';
import DiscussionPage from 'flarum/forum/components/DiscussionPage';

export default function () {
  // Debug flag getter - lazily evaluated to avoid initialization issues
  const getDebug = () => app.forum?.attribute('debug') || false;

  // Configuration
  const CONFIG = {
    PRELOAD_SIZE: 20,           // Number of posts to preload
    INITIAL_DISTANCE: 5,        // Distance from end/start to trigger initial preload
    SCROLL_DISTANCE: 10,        // Distance from end/start to trigger scroll preload
    CACHE_LIMIT: 100,           // Maximum number of cached post batches
    INITIAL_DELAY: 500          // Delay before initial preload (ms)
  };

  // Preload state machine
  const PRELOAD_STATES = {
    IDLE: 'idle',
    PRELOADING_FORWARD: 'preloading_forward',
    PRELOADING_BACKWARD: 'preloading_backward',
    COMPLETED: 'completed'
  };

  // Track preload state
  const preloadState = {
    lastDiscussionId: null,
    state: PRELOAD_STATES.IDLE,
    scrollTriggered: false
  };

  // Initialize posts cache if not exists
  if (!app.cache) {
    app.cache = {};
  }
  if (!app.cache.posts) {
    const LRUCache = require('./utils/LRUCache').default;
    app.cache.posts = new LRUCache(CONFIG.CACHE_LIMIT);
  }

  // Helper to create cache key for posts
  const createPostCacheKey = (postIds) => {
    return JSON.stringify({ type: 'posts', ids: postIds.sort() });
  };

  // Helper to get valid post IDs from discussion
  const getValidPostIds = (discussion) => {
    if (!discussion) return null;
    const postIds = discussion.postIds();
    return (postIds && postIds.length > 0) ? postIds : null;
  };

  // Helper to calculate position in discussion
  const calculatePosition = (discussion, loadedPosts) => {
    const allPostIds = getValidPostIds(discussion);
    if (!allPostIds || !loadedPosts || loadedPosts.length === 0) {
      return null;
    }

    const firstLoadedPost = loadedPosts[0];
    const lastLoadedPost = loadedPosts[loadedPosts.length - 1];
    const firstLoadedId = firstLoadedPost ? String(firstLoadedPost.id()) : null;
    const lastLoadedId = lastLoadedPost ? String(lastLoadedPost.id()) : null;

    if (!firstLoadedId || !lastLoadedId) {
      return null;
    }

    const firstLoadedIndex = allPostIds.indexOf(firstLoadedId);
    const lastLoadedIndex = allPostIds.indexOf(lastLoadedId);
    const distanceFromEnd = allPostIds.length - lastLoadedIndex - 1;

    return {
      allPostIds,
      firstLoadedIndex,
      lastLoadedIndex,
      distanceFromEnd,
      totalPosts: allPostIds.length
    };
  };

  // Unified preload function
  const preloadPosts = (discussion, direction) => {
    // Check if already preloading or completed
    if (preloadState.state !== PRELOAD_STATES.IDLE) {
      return;
    }

    const allPostIds = getValidPostIds(discussion);
    if (!allPostIds) {
      return;
    }

    // Get post IDs based on direction
    const postIds = direction === 'forward' 
      ? allPostIds.slice(-CONFIG.PRELOAD_SIZE)
      : allPostIds.slice(0, CONFIG.PRELOAD_SIZE);
    
    const cacheKey = createPostCacheKey(postIds);

    // Skip if already cached
    if (app.cache.posts.has(cacheKey)) {
      if (getDebug()) {
        console.log(`[Preload] ${direction === 'forward' ? 'Last' : 'First'} ${CONFIG.PRELOAD_SIZE} posts already cached`);
      }
      return;
    }

    // Update state machine
    preloadState.state = direction === 'forward' 
      ? PRELOAD_STATES.PRELOADING_FORWARD 
      : PRELOAD_STATES.PRELOADING_BACKWARD;

    const params = {
      include: ['user', 'discussion', 'editedUser', 'hiddenUser'].join(','),
      filter: { id: postIds }
    };

    if (getDebug()) {
      console.log(`[Preload] Loading ${direction === 'forward' ? 'last' : 'first'} ${postIds.length} posts in background`);
    }

    // Preload in background
    app.store.find('posts', params)
      .then((results) => {
        app.cache.posts.set(cacheKey, results);
        preloadState.state = PRELOAD_STATES.COMPLETED;
        
        if (getDebug()) {
          console.log(`[Preload] ✓ ${direction === 'forward' ? 'Last' : 'First'} posts cached successfully`);
        }
      })
      .catch((error) => {
        preloadState.state = PRELOAD_STATES.IDLE;
        if (getDebug()) {
          console.error('[Preload] ✗ Failed to preload posts:', error);
        }
      });
  };

  // Intercept app.store.find to use cached posts
  const originalStoreFind = app.store.find.bind(app.store);
  app.store.find = function (type, ...args) {
    if (type === 'posts' && args[0] && typeof args[0] === 'object' && args[0].filter && args[0].filter.id) {
      const postIds = Array.isArray(args[0].filter.id) ? args[0].filter.id : [args[0].filter.id];
      const cacheKey = createPostCacheKey(postIds);
      
      if (app.cache.posts.has(cacheKey)) {
        if (getDebug()) {
          console.log('[Cache] ✓ Using cached posts:', postIds.length, 'posts');
        }
        return Promise.resolve(app.cache.posts.get(cacheKey));
      }
    }
    
    return originalStoreFind(type, ...args).then((results) => {
      // Cache the result
      if (type === 'posts' && args[0] && typeof args[0] === 'object' && args[0].filter && args[0].filter.id) {
        const postIds = Array.isArray(args[0].filter.id) ? args[0].filter.id : [args[0].filter.id];
        const cacheKey = createPostCacheKey(postIds);
        app.cache.posts.set(cacheKey, results);
      }
      return results;
    });
  };

  // Override DiscussionPage to add preload logic
  extend(DiscussionPage.prototype, 'show', function (result, discussion) {
    const discussionId = discussion.id();
    
    // Reset state when viewing a new discussion
    if (preloadState.lastDiscussionId !== discussionId) {
      preloadState.lastDiscussionId = discussionId;
      preloadState.state = PRELOAD_STATES.IDLE;
      preloadState.scrollTriggered = false;
    }

    const stream = this.stream;
    if (!stream) {
      return;
    }

    // Wait a bit for the initial load to complete
    setTimeout(() => {
      if (stream.number < stream.visibleStart  || stream.number > stream.visibleEnd) {
        return;
      }

      const loadedPosts = stream.posts().filter(p => p);
      const position = calculatePosition(discussion, loadedPosts);
      
      if (!position) {
        return;
      }

      // Only preload if in IDLE state
      if (preloadState.state === PRELOAD_STATES.IDLE) {
        // If loaded at the end, preload first posts
        if (position.distanceFromEnd <= CONFIG.INITIAL_DISTANCE) {
          if (getDebug()) {
            console.log('[Preload] Discussion loaded at end (distance:', position.distanceFromEnd, '), preloading first posts');
          }
          preloadPosts(discussion, 'backward');
        }
        // If loaded at the beginning or middle, preload last posts
        else if (position.distanceFromEnd > CONFIG.INITIAL_DISTANCE) {
          if (getDebug()) {
            console.log('[Preload] Discussion loaded, not at end (distance:', position.distanceFromEnd, '), preloading last posts');
          }
          preloadPosts(discussion, 'forward');
        }
      }
    }, CONFIG.INITIAL_DELAY);
  });

  // Monitor PostStream updates to detect scroll to end/beginning
  extend(DiscussionPage.prototype, 'oncreate', function () {
    if (!this.stream) {
      return;
    }

    const stream = this.stream;
    const originalUpdate = stream.update.bind(stream);
    
    stream.update = function () {
      const result = originalUpdate();
      
      const discussion = this.discussion;
      if (!discussion || !preloadState.lastDiscussionId || preloadState.scrollTriggered) {
        return result;
      }

      if (this.visibleStart === undefined || this.visibleEnd === undefined) {
        return result;
      }

      const loadedPosts = this.posts().filter(p => p);
      const position = calculatePosition(discussion, loadedPosts);
      
      if (!position) {
        return result;
      }

      // If scrolling near end and haven't triggered preload yet
      if (position.distanceFromEnd <= CONFIG.SCROLL_DISTANCE && 
          !preloadState.scrollTriggered && 
          preloadState.state === PRELOAD_STATES.IDLE) {
        preloadState.scrollTriggered = true;
        
        if (getDebug()) {
          console.log('[Preload] User scrolling to end, preloading last posts');
        }
        
        preloadPosts(discussion, 'forward');
      }
      // If scrolling near beginning and haven't triggered preload yet
      else if (position.firstLoadedIndex <= CONFIG.SCROLL_DISTANCE && 
               !preloadState.scrollTriggered && 
               preloadState.state === PRELOAD_STATES.IDLE) {
        preloadState.scrollTriggered = true;
        
        if (getDebug()) {
          console.log('[Preload] User scrolling to beginning, preloading first posts');
        }
        
        preloadPosts(discussion, 'backward');
      }

      return result;
    };
  });
}
