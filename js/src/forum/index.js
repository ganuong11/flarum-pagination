import app from 'flarum/common/app';
import { extend, override } from 'flarum/common/extend';

import DiscussionComposer from 'flarum/forum/components/DiscussionComposer';
import DiscussionControls from 'flarum/forum/utils/DiscussionControls';

import addUserPreference from './addUserPreference';
import overrideDiscussionListState from './overrideDiscussionListState';
import overrideDiscussionList from './overrideDiscussionList';
import overrideDiscussionPage from './overrideDiscussionPage';
import LRUCache from './utils/LRUCache';


app.initializers.add('foskym/flarum-pagination', () => {
  // Initialize LRU cache with a limit of 20 pages
  app.cache = app.cache || {};
  app.cache.pagination = new LRUCache(20);

  addUserPreference();
  overrideDiscussionListState();
  overrideDiscussionList();
  overrideDiscussionPage();

  extend(DiscussionControls, 'deleteAction', function () {
    if (!this.usePaginationMode) {
      return;
    }

    if (app.discussions) {
      // Clear LRU cache on delete action
      if (app.cache && app.cache.pagination) {
        app.cache.pagination.clear();
      }
      let page = app.discussions.location.page;
      app.discussions.refresh(page);
    }
  });

  extend(DiscussionComposer.prototype, 'onsubmit', function () {
    if (!this.usePaginationMode) {
      return;
    }

    if (app.discussions) {
      // Clear LRU cache on new discussion submission
      if (app.cache && app.cache.pagination) {
        app.cache.pagination.clear();
      }
      // let page = app.discussions.location.page;
      app.discussions.refresh();
    }
  });
}, -2); // load later to deal with `walsgit-discussion-cards`
