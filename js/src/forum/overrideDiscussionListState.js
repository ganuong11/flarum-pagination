import app from 'flarum/common/app';
import { override } from 'flarum/common/extend';
import DiscussionListState from 'flarum/forum/states/DiscussionListState';
import Stream from 'flarum/common/utils/Stream';

import determineMode from './utils/determineMode';

export default function () {
  DiscussionListState.prototype.initOptions = function () {
    this.options = {
      cacheDiscussions: app.forum.attribute('foskym-pagination.cacheDiscussions'),
      perPage: app.forum.attribute('foskym-pagination.perPage'),
      perLoadMore: app.forum.attribute('foskym-pagination.perLoadMore'),
      perIndexInit: app.forum.attribute('foskym-pagination.perIndexInit'),
      leftEdges: 4,
      rightEdges: 5,
    };
    this.usePaginationMode = determineMode();

    this.optionInitialized = true;
  };

  override(DiscussionListState.prototype, 'refresh', function (original, page = 1) {
    if (!this.optionInitialized) this.initOptions();

    if (!this.usePaginationMode) {
      this.pageSize = this.options.perLoadMore;
      return original(page);
    }

    this.initialLoading = true;
    this.loadingPrev = false;
    this.loadingNext = false;

    this.isRefreshing = true;

    // Clear discussion cache on explicit refresh
    if (app.cache && app.cache.discussions) {
      app.cache.discussions.clear();
    }

    this.clear();

    this.location = { page };

    return this.loadPage(page)
      .then((results) => {
        this.pages = [];
        this.parseResults(this.location.page, results);
      })
      .finally(() => {
        this.initialLoading = false;
        this.isRefreshing = false;
      });
  });

  // Helper function to create cache key
  DiscussionListState.prototype.createCacheKey = function (page, reqParams) {
    return JSON.stringify({
      page,
      include: reqParams['include'],
      filter: reqParams['filter'],
      sort: reqParams['sort']
    });
  };

  // Helper function to preload next page
  DiscussionListState.prototype.preloadNextPage = function (page, reqParams, results) {
    if (!this.options.cacheDiscussions || !this.usePaginationMode || !results.payload?.links?.next) {
      return;
    }

    const nextPage = page + 1;
    const nextCacheKey = this.createCacheKey(nextPage, reqParams);

    // Only preload if not already cached
    if (app.cache && app.cache.discussions && !app.cache.discussions.has(nextCacheKey)) {
      const include = Array.isArray(reqParams.include) ? reqParams.include.join(',') : reqParams.include;
      const nextOffset = this.options.perPage * (nextPage - 1);
      const nextParams = {
        ...reqParams,
        page: {
          ...reqParams.page,
          offset: nextOffset,
          limit: this.options.perPage,
        },
        include,
      };

      // Preload in background without blocking
      app.store.find(this.type, nextParams).then((nextResults) => {
        if (app.cache && app.cache.discussions) {
          app.cache.discussions.set(nextCacheKey, nextResults);
        }
      }).catch(() => {
        // Silently ignore preload errors
      });
    }
  };

  override(DiscussionListState.prototype, 'loadPage', function (original, page = 1) {
    const reqParams = this.requestParams();
    if (!this.optionInitialized) this.initOptions();
    
    const cacheKey = this.createCacheKey(page, reqParams);

    const preloadedDiscussions = app.preloadedApiDocument();
    if (preloadedDiscussions) {
      this.initialLoading = false;
      this.isRefreshing = false;
      this.totalDiscussionCount = Stream(preloadedDiscussions.payload.jsonapi.totalResultsCount);

      // Cache preloaded discussions in discussions cache
      if (this.options.cacheDiscussions && app.cache && app.cache.discussions) {
        app.cache.discussions.set(cacheKey, preloadedDiscussions);
        // Preload next page
        this.preloadNextPage(page, reqParams, preloadedDiscussions);
      }

      return Promise.resolve(preloadedDiscussions);
    }

    // Use discussions cache when caching is enabled (for both pagination and LoadMore modes)
    if (!this.isRefreshing && this.options.cacheDiscussions) {
      // Check if page exists in discussions cache
      if (app.cache && app.cache.discussions && app.cache.discussions.has(cacheKey)) {
        const cachedData = app.cache.discussions.get(cacheKey);

        // Preload next page even when returning cached data
        this.preloadNextPage(page, reqParams, cachedData);

        // for `walsgit/flarum-discussion-cards`
        // if resolve at first, the card items would not redraw at `cache mode`.
        this.initialLoading = true;
        m.redraw();
        return new Promise((resolve) => setTimeout(() => resolve(cachedData), 50));
      }
    }

    const include = Array.isArray(reqParams.include) ? reqParams.include.join(',') : reqParams.include;

    let newOffset, newLimit;

    if (this.usePaginationMode) {
      newOffset = this.options.perPage * (page - 1);
      newLimit = this.options.perPage;
    } else {
      newOffset = this.options.perIndexInit * Math.min(page - 1, 1) + this.options.perLoadMore * Math.max(page - 2, 0);
      newLimit = newOffset == 0 ? this.options.perIndexInit : this.options.perLoadMore;
    }

    const params = {
      ...reqParams,
      page: {
        ...reqParams.page,
        offset: newOffset,
        limit: newLimit,
      },
      include,
    };

    return app.store.find(this.type, params).then((results) => {
      // Store results in discussions cache for both pagination and LoadMore modes
      if (this.options.cacheDiscussions && app.cache && app.cache.discussions) {
        app.cache.discussions.set(cacheKey, results);
        // Preload next page
        this.preloadNextPage(page, reqParams, results);
      }

      return results;
    });
  });


  // for `walsgit-discussion-cards`, might cause other extensions error?
  override(DiscussionListState.prototype, 'getAllItems', function (original) {
    if (!'walsgit-discussion-cards' in flarum.extensions) return original();

    return this.extraDiscussions.concat(
      this.getPages(true)
        .map((pg) => pg.items)
        .flat()
    );
  })

  // for `walsgit-discussion-cards`, might cause other extensions error?
  override(DiscussionListState.prototype, 'getPages', function (original, getAllPages = false) {
    const allPages = original();
    if (!'walsgit-discussion-cards' in flarum.extensions) return allPages;

    if (getAllPages) return allPages;
    return [allPages.find((page) => page.number === this.location.page)]
  })

  override(DiscussionListState.prototype, 'parseResults', function (original, pg, results) {
    if (!this.usePaginationMode) {
      return original(pg, results);
    }
    const pageNum = Number(pg);

    const links = results.payload?.links || {};

    const page = {
      number: pageNum,
      items: results,
      hasNext: !!links?.next,
      hasPrev: !!links?.prev,
    };

    this.hasPage = function (page) {
      let allPages = this.getPages(true);
      if (allPages.length == 0) return false;
      for (let i = 0; i < allPages.length; i++) {
        if (allPages[i].number == page) return true;
      }
      return false;
    };

    if (!this.hasPage(pageNum)) {
      this.pages.push(page);
    }

    this.pages = this.pages.sort((a, b) => a.number - b.number)

    this.location = { page: pageNum };

    this.totalDiscussionCount = Stream(results.payload.jsonapi.totalResultsCount);

    this.getTotalPages = function () {
      return Math.ceil(this.totalDiscussionCount() / this.options.perPage);
    };

    this.page = Stream(page);
    this.perPage = Stream(this.options.perPage);
    this.totalPages = Stream(this.getTotalPages());

    this.ctrl = {
      scrollToTop: function () {
        // only IndexPage
        const container = document.querySelector('#content > .IndexPage > .container');
        const header = document.querySelector('#header')
        let offsetY = 0;
        if (header) {
          offsetY = header.clientHeight;
        }
        if (container) {
          const targetPosition = container.getBoundingClientRect().top + window.scrollY - offsetY;

          // scroll after redraw completely
          setTimeout(() => {
            window.scrollTo({ top: targetPosition, behavior: 'smooth' });
          }, 50);
        }
      },
      prevPage: function () {
        let current = this.page().number;
        --current;

        if (current < 1) {
          return;
        }

        this.page(current);
        let next = current;
        this.loadingPrev = true;
        this.loadPage(next).then((results) => {
          this.parseResults(next, results);
          this.loadingPrev = false;

          this.ctrl.scrollToTop();
        });
      }.bind(this),

      nextPage: function () {
        let current = this.page().number;
        ++current;

        if (current > this.totalPages()) {
          current = this.totalPages();
          return;
        }

        this.page(current);
        let next = current;
        this.loadingNext = true;
        this.loadPage(next).then((results) => {
          this.parseResults(next, results);
          this.loadingNext = false;

          this.ctrl.scrollToTop();
        });
      }.bind(this),

      toPage: function (page) {
        if (this.page().number == Number(page) || page < 1 || page > this.totalPages()) return;

        this.page(Number(page));
        let next = Number(page);

        this.initialLoading = true;

        this.loadPage(next).then((results) => {
          this.parseResults(next, results);
          this.initialLoading = false;

          this.ctrl.scrollToTop();
        });
      }.bind(this),

      pageList: function () {
        let p = [],
          left = Math.max(parseInt(this.page().number) - this.options.leftEdges, 1),
          right = Math.min(parseInt(this.page().number) + this.options.rightEdges, this.totalPages());

        for (let i = left; i <= right; i++) {
          p.push(i);
        }

        return p;
      }.bind(this),
    };

    m.redraw();
  });

  override(DiscussionListState.prototype, 'addDiscussion', function (original, discussion) {
    if (!this.usePaginationMode) {
      return original(discussion);
    }

    // Clear discussion cache when discussion is added
    if (app.cache && app.cache.discussions) {
      app.cache.discussions.clear();
    }

    return original(discussion);
  });

  override(DiscussionListState.prototype, 'deleteDiscussion', function (original, discussion) {
    if (!this.usePaginationMode) {
      return original(discussion);
    }

    // Clear discussion cache when discussion is deleted
    if (app.cache && app.cache.discussions) {
      app.cache.discussions.clear();
    }

    return original(discussion);
  });

  override(DiscussionListState.prototype, 'clear', function (original) {
    // Clear discussion cache when discussion list is cleared
    if (app.cache && app.cache.discussions) {
      app.cache.discussions.clear();
    }

    return original();
  });
}
