/**
 * @provides javelin-behavior-codenav
 */

// Make identifiers in diffs clickable. Hovering an identifier highlights it
// and its other occurrences in the same file. Clicking it opens a popover
// with what the code navigation providers (e.g. Searchfox) know about it.
//
// The moz-extensions resource map can't express dependencies on core
// resources, so CodeNavEventListener requires them before initializing this.
//
// With Quicksand, this runs again for every page that shows a revision, but
// the page as a whole stays loaded. Global listeners are installed once, and
// each page's configuration is kept by its Quicksand page ID, the way
// "differential-populate" does it.
//
// Identifiers aren't focusable: a diff has thousands. From the keyboard, the
// "i" shortcut opens the popover of the identifier at the selection or text
// cursor (with caret browsing, F7).
JX.behavior('codenav', function(config, statics) {

  // The ID of the page that ran this behavior. Quicksand's current page ID
  // is a counter of new pages, so the page shown after going back is
  // tracked from "quicksand-redraw" instead.
  var page_id = JX.Quicksand ? JX.Quicksand.getCurrentPageID() : null;

  var markClasses = {
    defined: 'codenav-stack-defined',
    changed: 'codenav-stack-changed',
    signature: 'codenav-stack-signature',
    removed: 'codenav-stack-removed'
  };

  // Tables already marked. A replaced table is a new one.
  statics.markedTables = statics.markedTables || new WeakSet();
  var markedTables = statics.markedTables;

  function loadMarks(page_config, page_id) {
    var changesets = JX.DOM.scry(
      document.body,
      'div',
      'differential-changeset');
    if (!changesets.length) {
      return;
    }

    // Any changeset of the diff identifies it. When two diffs are compared,
    // the old side belongs to the other diff, so marks would be wrong there.
    var data = JX.Stratcom.getData(changesets[0]);
    if (!data.right || data.left !== data.right) {
      return;
    }

    var request = new JX.Request(page_config.annotationsURI, function(r) {
      statics.marks[page_id] = r.marks || {};
      // The functions of the first run, which installed everything; this
      // run may have returned early.
      statics.applyMarks();
    });
    request.setData({changesetID: data.right});
    request.send();
  }

  function applyMarks() {
    var marks = statics.marks[statics.pageID];
    if (!marks) {
      return;
    }

    var changesets = JX.DOM.scry(
      document.body,
      'div',
      'differential-changeset');
    for (var ii = 0; ii < changesets.length; ii++) {
      var data = JX.Stratcom.getData(changesets[ii]);
      if (!data.right || data.left !== data.right) {
        continue;
      }
      var list = marks[data.right];
      if (!list) {
        continue;
      }
      var table = changesets[ii].querySelector('table.differential-diff');
      if (!table || markedTables.has(table)) {
        continue;
      }
      markedTables.add(table);
      markTable(data.right, list);
    }
  }

  // Each mark is [side, line, column, length, kind].
  function markTable(changeset_id, list) {
    for (var ii = 0; ii < list.length; ii++) {
      var mark = list[ii];
      var cell = getCodeCell(changeset_id, mark[0], mark[1]);
      if (!cell) {
        continue;
      }
      var token = getTokenAt(cell, mark[2]);
      if (token && markClasses[mark[4]]) {
        JX.DOM.alterClass(token, markClasses[mark[4]], true);
      }
    }
  }

  // The cell with the code of a line, which follows its line number cell.
  function getCodeCell(changeset_id, side, line) {
    var id = 'C' + changeset_id + (side === 'old' ? 'O' : 'N') + 'L' + line;
    var number = document.getElementById(id);
    if (!number) {
      return null;
    }
    for (var node = number.nextElementSibling; node;
        node = node.nextElementSibling) {
      if (node.nodeName === 'TD' && !node.classList.contains('copy')) {
        return node;
      }
    }
    return null;
  }

  // The name token starting at a column of a cell's text, counted as in
  // the file (see getSourceText()).
  function getTokenAt(cell, col) {
    var offset = 0;
    var found = null;
    var visit = function(node) {
      if (found || offset > col) {
        return;
      }
      if (node.nodeType === Node.TEXT_NODE) {
        offset += node.nodeValue.length;
        return;
      }
      if (node.nodeType !== Node.ELEMENT_NODE ||
          node.hasAttribute('data-aural')) {
        return;
      }
      if (offset === col && node !== cell && isNameToken(node)) {
        found = node;
        return;
      }
      var copy = node.getAttribute('data-copy-text');
      if (copy !== null) {
        offset += copy.length;
        return;
      }
      for (var child = node.firstChild; child; child = child.nextSibling) {
        visit(child);
      }
    };
    visit(cell);
    return found;
  }

  statics.pages = statics.pages || {};
  statics.pages[page_id] = config;
  statics.pageID = page_id;

  // Marks for identifiers the stack changes, by page and changeset.
  statics.marks = statics.marks || {};
  if (config.annotationsURI) {
    loadMarks(config, page_id);
  }

  if (statics.installed) {
    return;
  }
  statics.installed = true;
  statics.applyMarks = applyMarks;

  // The configuration of the page being shown, or null if code navigation
  // is off on it.
  function getConfig() {
    return statics.pages[statics.pageID] || null;
  }

  // Pygments classes of name tokens, e.g. "nf" for function names. Keywords,
  // literals, comments and decorators are not identifiers worth looking up.
  var nameClasses = [
    'n', 'na', 'nc', 'ne', 'nf', 'fm', 'nn', 'no', 'nv', 'nx', 'py',
    'vc', 'vg', 'vi', 'vm'
  ];
  var nameSelector = '.differential-diff span.' + nameClasses.join(
    ', .differential-diff span.');
  var namePattern = /^[A-Za-z_$][A-Za-z0-9_$]*$/;

  var classHover = 'codenav-hover';
  var classRelated = 'codenav-related';
  var classOpen = 'codenav-open';

  var popoverWidth = 420;

  // A click opens the popover only once it's clear it isn't the start of a
  // double click, which selects the word instead.
  var doubleClickDelay = 250;

  var hovered = null;
  var highlighted = [];
  var menu = null;
  var openToken = null;
  var requestToken = 0;

  // How long to wait for a popover, in milliseconds. Lookups the server
  // makes, e.g. on Searchfox, time out sooner, so this is only reached if
  // something else is wrong.
  var popoverTimeout = 15000;
  var pendingOpen = null;

  // Changeset node => {count, names}, where "names" is a Map from each name
  // to its tokens in the changeset, and "count" is the number of spans in the
  // changeset when the index was built. Changesets render lazily and their
  // content can be replaced, e.g. to show more context, so an index whose
  // count no longer matches, or that doesn't contain the hovered token, is
  // rebuilt.
  var indexes = new WeakMap();

  function isNameToken(node) {
    if (!node || node.nodeType !== 1 || node.nodeName !== 'SPAN') {
      return false;
    }

    for (var ii = 0; ii < nameClasses.length; ii++) {
      if (node.classList.contains(nameClasses[ii])) {
        return true;
      }
    }

    return false;
  }

  // Find the identifier token for an event target, if any.
  function getToken(node) {
    // If only part of an identifier was edited, the edited part is wrapped in
    // a "bright" span inside the token.
    if (node && node.nodeName === 'SPAN' &&
        node.classList.contains('bright')) {
      node = node.parentNode;
    }

    if (!isNameToken(node)) {
      return null;
    }

    // Only source lines are interesting, not code in inline comments.
    if (!node.closest('.differential-diff') ||
        node.closest('.differential-inline-comment')) {
      return null;
    }

    if (!namePattern.test(getName(node))) {
      return null;
    }

    return node;
  }

  function getName(token) {
    return token.textContent;
  }

  function getChangeset(token) {
    return token.closest('.differential-changeset');
  }

  function buildIndex(changeset) {
    // A Map, because names like "hasOwnProperty" or "__proto__" are
    // identifiers too.
    var names = new Map();
    var tokens = changeset.querySelectorAll(nameSelector);
    for (var ii = 0; ii < tokens.length; ii++) {
      var token = tokens[ii];
      if (token.closest('.differential-inline-comment')) {
        continue;
      }
      var name = getName(token);
      if (!names.has(name)) {
        names.set(name, []);
      }
      names.get(name).push(token);
    }

    var entry = {
      count: changeset.getElementsByTagName('span').length,
      names: names
    };
    indexes.set(changeset, entry);
    return entry;
  }

  // The tokens with the same name as a token in its changeset.
  function getRelatedTokens(token) {
    var changeset = getChangeset(token);
    if (!changeset) {
      return [token];
    }

    var name = getName(token);
    var entry = indexes.get(changeset);
    var count = changeset.getElementsByTagName('span').length;
    var is_stale = !entry ||
      entry.count !== count ||
      !entry.names.has(name) ||
      entry.names.get(name).indexOf(token) === -1;
    if (is_stale) {
      entry = buildIndex(changeset);
    }

    return entry.names.get(name) || [token];
  }

  function highlight(token) {
    if (token === hovered) {
      return;
    }
    unhighlight();

    hovered = token;
    var related = getRelatedTokens(token);
    for (var ii = 0; ii < related.length; ii++) {
      if (related[ii] !== token) {
        JX.DOM.alterClass(related[ii], classRelated, true);
        highlighted.push(related[ii]);
      }
    }
    JX.DOM.alterClass(token, classHover, true);
    highlighted.push(token);
  }

  function unhighlight() {
    for (var ii = 0; ii < highlighted.length; ii++) {
      JX.DOM.alterClass(highlighted[ii], classHover, false);
      JX.DOM.alterClass(highlighted[ii], classRelated, false);
    }
    highlighted = [];
    hovered = null;
  }

  function getMenu() {
    if (!menu) {
      menu = new JX.PHUIXDropdownMenu(null)
        .setWidth(popoverWidth)
        .setDisableAutofocus(true);
      menu.listen('close', function() {
        if (openToken) {
          JX.DOM.alterClass(openToken, classOpen, false);
          openToken = null;
        }
        // Ignore the response of a request that is still in flight.
        requestToken++;
      });
    }
    return menu;
  }

  function newMessage(text) {
    return JX.$N(
      'div',
      {className: 'codenav-popover-message'},
      text);
  }

  function newLoadingMessage(text) {
    var spinner = JX.$N(
      'span',
      {className: 'phui-icon-view phui-font-fa fa-spinner ph-spin ' +
        'codenav-popover-spinner'});
    return JX.$N(
      'div',
      {className: 'codenav-popover-message'},
      [spinner, text]);
  }

  // Show content in the popover, wrapped in a frame that can scroll if the
  // content is taller than the space around the identifier. A popover
  // opened from the keyboard takes the focus, so its links can be reached.
  function setPopoverContent(dropdown, token, content, focus) {
    var frame = JX.$N('div', {className: 'codenav-popover-frame'}, content);
    dropdown.setContent(frame);
    positionPopover(dropdown, token, frame);
    if (focus) {
      var links = JX.DOM.scry(frame, 'a');
      if (links.length) {
        JX.DOM.focus(links[0]);
      }
    }
  }

  // Show the popover below the identifier, or above it if it only fits
  // there. If it fits on neither side, use the side with more space and
  // let the popover scroll. Horizontally, keep it inside the viewport.
  function positionPopover(dropdown, token, frame) {
    var margin = 8;
    var gap = 2;

    var token_pos = JX.$V(token);
    var token_dim = JX.Vector.getDim(token);
    var scroll = JX.Vector.getScroll();
    var viewport = JX.Vector.getViewport();

    var below = token_pos.y + token_dim.y + gap;
    var space_below = scroll.y + viewport.y - margin - below;
    var space_above = token_pos.y - gap - (scroll.y + margin);

    frame.style.maxHeight = '';
    var menu_dim = dropdown.getMenuNodeDimensions();

    var y;
    if (menu_dim.y <= space_below) {
      y = below;
    } else if (menu_dim.y <= space_above) {
      y = token_pos.y - gap - menu_dim.y;
    } else {
      // The menu's padding and border take up space around the frame.
      var chrome = menu_dim.y - frame.offsetHeight;
      var space = Math.max(space_below, space_above);
      frame.style.maxHeight = Math.max(space - chrome, 0) + 'px';
      menu_dim = dropdown.getMenuNodeDimensions();
      if (space_below >= space_above) {
        y = below;
      } else {
        y = token_pos.y - gap - menu_dim.y;
      }
    }

    // Unlike the window width, the root element's width excludes the
    // vertical scrollbar.
    var width = document.documentElement.clientWidth || viewport.x;
    var max_x = scroll.x + width - menu_dim.x - margin;
    var x = Math.max(scroll.x + margin, Math.min(token_pos.x, max_x));

    dropdown.setPosition(new JX.Vector(x, y));
  }

  function openPopover(token, page_config, from_keyboard) {
    // The token may be gone, e.g. if the changeset was reloaded meanwhile.
    if (!token.isConnected) {
      return;
    }

    var changeset = getChangeset(token);
    if (!changeset) {
      return;
    }

    var changesetID = JX.Stratcom.getData(changeset).right;
    if (!changesetID) {
      return;
    }

    var dropdown = getMenu();
    dropdown.close();

    dropdown.open();
    setPopoverContent(
      dropdown,
      token,
      newLoadingMessage(page_config.loadingText));

    openToken = token;
    JX.DOM.alterClass(token, classOpen, true);

    var current = ++requestToken;
    var request = new JX.Request(page_config.popoverURI, function(response) {
      if (current !== requestToken) {
        return;
      }
      // The server always says something, but an empty popover would look
      // like it is still loading.
      var content = response.markup ?
        JX.$H(response.markup) :
        newMessage(page_config.emptyText);
      setPopoverContent(dropdown, token, content, from_keyboard);
    });
    request.listen('error', function(error) {
      if (current !== requestToken) {
        return;
      }
      // A response that arrives later is for a popover nobody waits for.
      requestToken++;
      var text = (error === JX.Request.ERROR_TIMEOUT) ?
        page_config.timeoutText :
        page_config.errorText;
      setPopoverContent(dropdown, token, newMessage(text));
    });
    request.setTimeout(popoverTimeout);

    var text = getLineText(token);
    var position = getPosition(token);

    // When two diffs are compared, the left side is another diff's file, so
    // positions on it mean nothing to the analysis of this one. Its line
    // numbers name that other changeset, sometimes as new lines.
    var data = JX.Stratcom.getData(changeset);
    if (position.changesetID !== String(changesetID) ||
        (data.left !== data.right && position.side === 'old')) {
      position = {side: null, line: null};
    }
    request.setData({
      changesetID: changesetID,
      name: getName(token),
      before: text.before.slice(-200),
      after: text.after.slice(0, 200),
      side: position.side,
      line: position.line,
      col: text.before.length
    });
    request.send();
  }

  // The changeset, side ("old" or "new") and line number of a token. Line
  // number cells have IDs like "C123NL45" (changeset 123, new line 45), and
  // come before the code cell in its row.
  function getPosition(token) {
    var cell = token.closest('td');
    var node = cell ? cell.previousElementSibling : null;
    for (; node; node = node.previousElementSibling) {
      var match = /^C(\d+)([ON])L(\d+)$/.exec(node.id || '');
      if (match) {
        return {
          changesetID: match[1],
          side: (match[2] === 'O') ? 'old' : 'new',
          line: parseInt(match[3], 10)
        };
      }
    }
    return {side: null, line: null};
  }

  // The whole text before and after a token on its line, e.g. "  " and
  // "* e;" for "  Element* e;". The text before hints at what the token
  // refers to, and its length is the token's column.
  function getLineText(token) {
    var cell = token.closest('td');
    if (!cell) {
      return {before: '', after: ''};
    }
    return getSourceText(cell, token);
  }

  // The text of a cell as it is in the file, before and after a node in
  // it: without the "+ " or "- " the unified view adds for screen readers,
  // and with tabs, which are shown as spaces, as tabs. Columns in it are
  // the analyzer's.
  function getSourceText(cell, token) {
    var text = {before: '', after: ''};
    var where = 'before';
    var visit = function(node) {
      if (node === token) {
        where = 'after';
        return;
      }
      if (node.nodeType === Node.TEXT_NODE) {
        text[where] += node.nodeValue;
        return;
      }
      if (node.nodeType !== Node.ELEMENT_NODE ||
          node.hasAttribute('data-aural')) {
        return;
      }
      var copy = node.getAttribute('data-copy-text');
      if (copy !== null) {
        text[where] += copy;
        return;
      }
      for (var child = node.firstChild; child; child = child.nextSibling) {
        visit(child);
      }
    };
    visit(cell);
    return text;
  }

  function cancelPendingOpen() {
    if (pendingOpen !== null) {
      clearTimeout(pendingOpen);
      pendingOpen = null;
    }
  }

  JX.Stratcom.listen('mouseover', null, function(e) {
    if (!getConfig()) {
      return;
    }

    var token = getToken(e.getTarget());
    if (token) {
      highlight(token);
    } else if (hovered) {
      unhighlight();
    }
  });

  JX.Stratcom.listen('click', null, function(e) {
    var page_config = getConfig();
    if (!page_config) {
      return;
    }

    // Only a plain left click opens the popover. Clicks with modifier keys
    // keep their usual meaning, e.g. Cmd+click for "Find Symbol".
    var raw = e.getRawEvent();
    if (raw.button !== 0 ||
        raw.ctrlKey || raw.metaKey || raw.shiftKey || raw.altKey) {
      return;
    }

    var token = getToken(e.getTarget());
    if (!token) {
      return;
    }

    // A click from the keyboard or assistive technology, which has no click
    // count, can't be part of a double click.
    if (raw.detail === 0) {
      e.kill();
      cancelPendingOpen();
      openPopover(token, page_config, true);
      return;
    }

    // The second click of a double click selects the word. Don't open the
    // popover the first click scheduled.
    if (raw.detail !== 1) {
      cancelPendingOpen();
      return;
    }

    // Don't get in the way of selecting text.
    var selection = window.getSelection();
    if (selection && !selection.isCollapsed) {
      return;
    }

    e.kill();
    cancelPendingOpen();
    pendingOpen = setTimeout(function() {
      pendingOpen = null;
      if (getConfig() === page_config) {
        openPopover(token, page_config);
      }
    }, doubleClickDelay);
  });

  // The identifier at the selection or text cursor, if any.
  function getSelectedToken() {
    var selection = window.getSelection();
    if (!selection || !selection.rangeCount) {
      return null;
    }
    var nodes = [selection.focusNode, selection.anchorNode];
    for (var ii = 0; ii < nodes.length; ii++) {
      var node = nodes[ii];
      if (node && node.nodeType === Node.TEXT_NODE) {
        node = node.parentNode;
      }
      var token = getToken(node);
      if (token) {
        return token;
      }
    }
    return null;
  }

  new JX.KeyboardShortcut('i', config.shortcutText)
    .setHandler(function() {
      var page_config = getConfig();
      if (!page_config) {
        return;
      }
      var token = getSelectedToken();
      if (token) {
        cancelPendingOpen();
        openPopover(token, page_config, true);
      }
    })
    .register();

  // Changesets render lazily, and their content is replaced, so marks are
  // applied to each table as it appears. Showing more context adds rows to
  // a table instead, which is marked again; marking a row twice does
  // nothing.
  var markTimer = null;
  new MutationObserver(function(records) {
    for (var ii = 0; ii < records.length; ii++) {
      var node = records[ii].target;
      var table = node.closest ? node.closest('table.differential-diff') : null;
      if (table) {
        markedTables.delete(table);
      }
    }
    if (markTimer === null) {
      markTimer = setTimeout(function() {
        markTimer = null;
        applyMarks();
      }, 100);
    }
  }).observe(document.body, {childList: true, subtree: true});

  // Leaving a page with Quicksand leaves nothing of it open or highlighted.
  JX.Stratcom.listen('quicksand-redraw', null, function(e) {
    statics.pageID = e.getData().newResponseID;
    cancelPendingOpen();
    unhighlight();
    if (menu) {
      menu.close();
    }
  });

});
