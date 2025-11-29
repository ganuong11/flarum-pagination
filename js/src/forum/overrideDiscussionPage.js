import app from 'flarum/common/app';
import { override } from 'flarum/common/extend';
import DiscussionPage from 'flarum/forum/components/DiscussionPage';

export default function () {
  // Helper function to create cache key for posts
  const createPostCacheKey = (discussionId, near, include) => {
    return JSON.stringify({
      type: 'posts',
      discussionId,
      near: Math.floor(near / 20) * 20, // Normalize to page boundaries
      include
    });
  };

  // Helper function to preload next or previous page of posts
  const preloadAdjacentPostPage = (discussion, near) => {
    if (!app.cache || !app.cache.posts) {
      return;
    }

    const postsPerPage = 20; // Default Flarum posts per page
    const totalPosts = discussion.postIds().length;
    const nextNear = near + postsPerPage;
    const prevNear = near - postsPerPage;

    const include = ['user', 'discussion', 'editedUser', 'hiddenUser'].join(',');

    // Preload next page if not at the end
    if (nextNear <= totalPosts) {
      const nextCacheKey = createPostCacheKey(discussion.id(), nextNear, include);

      if (!app.cache.posts.has(nextCacheKey)) {
        const params = {
          include,
          filter: { discussion: discussion.id() },
          page: {
            near: nextNear,
          }
        };

        // Preload in background without blocking
        app.store.find('posts', params).then((results) => {
          if (app.cache && app.cache.posts) {
            app.cache.posts.set(nextCacheKey, results);
          }
        }).catch(() => {
          // Silently ignore preload errors
        });
      }
    } else {
      // At the end, preload previous page instead (backward caching)
      if (prevNear > 0) {
        const prevCacheKey = createPostCacheKey(discussion.id(), prevNear, include);

        if (!app.cache.posts.has(prevCacheKey)) {
          const params = {
            include,
            filter: { discussion: discussion.id() },
            page: {
              near: prevNear,
            }
          };

          // Preload in background without blocking
          app.store.find('posts', params).then((results) => {
            if (app.cache && app.cache.posts) {
              app.cache.posts.set(prevCacheKey, results);
            }
          }).catch(() => {
            // Silently ignore preload errors
          });
        }
      }
    }
  };

  override(DiscussionPage.prototype, 'show', function (original, discussion) {
    const result = original(discussion);

    // Preload adjacent page of posts after current page loads
    // Use setTimeout to ensure discussion.postIds() is available
    if (discussion) {
      setTimeout(() => {
        const near = this.near || 1;
        preloadAdjacentPostPage(discussion, near);
      }, 100);
    }

    return result;
  });

  override(DiscussionPage.prototype, 'loadResults', function (original, near = 0) {
    const discussion = this.discussion;
    
    if (!discussion) {
      return original(near);
    }

    const include = ['user', 'discussion', 'editedUser', 'hiddenUser'].join(',');
    const cacheKey = createPostCacheKey(discussion.id(), near, include);

    // Check if posts are in posts cache
    if (app.cache && app.cache.posts && app.cache.posts.has(cacheKey)) {
      const cachedData = app.cache.posts.get(cacheKey);
      
      // Preload adjacent page (next or previous) even when returning cached data
      preloadAdjacentPostPage(discussion, near);
      
      return Promise.resolve(cachedData);
    }

    // If not in cache, fetch from server
    return original(near).then((results) => {
      // Store results in posts cache
      if (app.cache && app.cache.posts && results) {
        app.cache.posts.set(cacheKey, results);
        
        // Preload adjacent page (next or previous)
        // Delay slightly to ensure discussion data is fully loaded
        setTimeout(() => {
          preloadAdjacentPostPage(discussion, near);
        }, 150);
      }

      return results;
    });
  });
}
