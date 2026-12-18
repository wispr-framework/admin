/*
 * wispr/admin — progressive multi-file upload field.
 *
 * Progressive enhancement: the real <input type="file" multiple> remains the form
 * value and is visible without this script. Here we only fill its DataTransfer
 * with dropped/selected files and draw the selected list. No blob: URL (image
 * preview uses FileReader's data: URL); server validation remains authoritative.
 */
(function () {
  'use strict';

  if (typeof window.DataTransfer !== 'function') {
    return;
  }

  function formatBytes(bytes) {
    if (bytes < 1024) {
      return bytes + ' B';
    }

    if (bytes < 1024 * 1024) {
      return Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    return (bytes / (1024 * 1024)).toLocaleString(undefined, { maximumFractionDigits: 1 }) + ' MB';
  }

  function replaceVars(template, values) {
    var text = String(template || '');

    Object.keys(values).forEach(function (key) {
      text = text.split(':' + key).join(String(values[key]));
    });

    return text;
  }

  function setup(wrap) {
    var field = wrap.querySelector('[data-upload]');
    var input = wrap.querySelector('[data-upload-input]');
    var list = wrap.querySelector('[data-upload-list]');
    var errorBox = wrap.querySelector('[data-upload-error]');

    if (!field || !input || !list || !errorBox) {
      return;
    }

    var maxFiles = Math.max(1, parseInt(wrap.getAttribute('data-max-files') || '1', 10));
    var maxBytes = parseInt(wrap.getAttribute('data-max-bytes') || '0', 10);
    var accept = String(wrap.getAttribute('data-accept') || '');
    var suffix = String(wrap.getAttribute('data-limit-suffix') || '');
    var allowed = accept.split(',').map(function (item) {
      return item.trim().toLowerCase();
    }).filter(Boolean);
    var messages = {
      type: wrap.getAttribute('data-msg-type') || '',
      size: wrap.getAttribute('data-msg-size') || '',
      count: wrap.getAttribute('data-msg-count') || '',
      duplicate: wrap.getAttribute('data-msg-duplicate') || '',
      remove: wrap.getAttribute('data-msg-remove') || '',
      full: wrap.getAttribute('data-full-title') || ''
    };
    var limit = wrap.querySelector('[data-upload-limit]');
    var title = wrap.querySelector('.uploadtitle');
    var transfer = new DataTransfer();
    var files = [];

    function allowedType(file) {
      if (allowed.length === 0) {
        return true;
      }

      var type = String(file.type || '').toLowerCase();
      var name = String(file.name || '').toLowerCase();

      return allowed.some(function (candidate) {
        if (candidate.indexOf('/') === -1) {
          return name.endsWith(candidate);
        }

        if (candidate.endsWith('/*')) {
          return type.indexOf(candidate.slice(0, -1)) === 0;
        }

        return type === candidate;
      });
    }

    function setError(lines) {
      errorBox.textContent = lines.join(' ');
      errorBox.hidden = lines.length === 0;
    }

    function syncInput() {
      transfer = new DataTransfer();
      files.forEach(function (file) {
        transfer.items.add(file);
      });
      input.files = transfer.files;
    }

    function render() {
      list.replaceChildren();
      list.hidden = files.length === 0;
      wrap.classList.toggle('is-full', files.length >= maxFiles);
      field.classList.toggle('is-full', files.length >= maxFiles);

      if (limit) {
        limit.textContent = files.length + ' / ' + maxFiles + suffix;
      }

      if (title) {
        title.textContent = files.length >= maxFiles && messages.full ? messages.full : String(title.getAttribute('data-default-title') || title.textContent);
      }

      files.forEach(function (file, index) {
        var item = document.createElement('li');
        item.className = 'uploaditem';

        var thumb = document.createElement('span');
        thumb.className = 'uploadthumb';

        if (String(file.type || '').indexOf('image/') === 0) {
          var preview = document.createElement('img');
          preview.alt = '';
          preview.loading = 'lazy';
          var reader = new FileReader();
          reader.onload = function () {
            if (typeof reader.result === 'string') {
              preview.src = reader.result;
            }
          };
          reader.readAsDataURL(file);
          thumb.appendChild(preview);
        } else {
          var extension = String(file.name || '').split('.').pop().toLowerCase();
          thumb.textContent = (extension || 'file').slice(0, 4).toUpperCase();
        }

        var info = document.createElement('span');
        info.className = 'uploadinfo';
        var name = document.createElement('span');
        name.className = 'uploadname';
        name.textContent = file.name;
        name.title = file.name;
        var meta = document.createElement('span');
        meta.className = 'uploadmeta';
        meta.textContent = formatBytes(file.size) + ' · ' + (file.type || 'file');
        info.appendChild(name);
        info.appendChild(meta);

        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'uploadremove';
        remove.setAttribute('aria-label', replaceVars(messages.remove, { name: file.name }));
        remove.title = replaceVars(messages.remove, { name: file.name });
        remove.textContent = '×';
        remove.addEventListener('click', function () {
          files.splice(index, 1);
          syncInput();
          setError([]);
          render();
        });

        item.appendChild(thumb);
        item.appendChild(info);
        item.appendChild(remove);
        list.appendChild(item);
      });
    }

    function addFiles(incoming) {
      var lines = [];

      Array.prototype.forEach.call(incoming, function (file) {
        if (files.length >= maxFiles) {
          lines.push(replaceVars(messages.count, { max: maxFiles }));
          return;
        }

        if (!allowedType(file)) {
          lines.push(replaceVars(messages.type, { name: file.name }));
          return;
        }

        if (maxBytes > 0 && file.size > maxBytes) {
          lines.push(replaceVars(messages.size, { name: file.name, size: formatBytes(maxBytes) }));
          return;
        }

        var duplicate = files.some(function (current) {
          return current.name === file.name && current.size === file.size && current.lastModified === file.lastModified;
        });

        if (duplicate) {
          lines.push(replaceVars(messages.duplicate, { name: file.name }));
          return;
        }

        files.push(file);
      });

      syncInput();
      setError(lines);
      render();
    }

    wrap.classList.add('is-enhanced');
    if (title && !title.getAttribute('data-default-title')) {
      title.setAttribute('data-default-title', title.textContent);
    }

    input.addEventListener('change', function () {
      if (input.files && input.files.length > 0) {
        var picked = Array.prototype.slice.call(input.files);
        input.value = '';
        addFiles(picked);
      }
    });

    var depth = 0;

    field.addEventListener('dragenter', function (event) {
      event.preventDefault();
      depth++;
      field.classList.add('is-dragover');
    });

    field.addEventListener('dragover', function (event) {
      event.preventDefault();
      if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'copy';
      }
    });

    field.addEventListener('dragleave', function (event) {
      event.preventDefault();
      depth = Math.max(0, depth - 1);
      if (depth === 0) {
        field.classList.remove('is-dragover');
      }
    });

    field.addEventListener('drop', function (event) {
      event.preventDefault();
      depth = 0;
      field.classList.remove('is-dragover');

      if (event.dataTransfer && event.dataTransfer.files.length > 0) {
        addFiles(event.dataTransfer.files);
      }
    });

    render();
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-upload-wrap]'), setup);

  // A file dropped outside the zone must not navigate the page to that file.
  ['dragover', 'drop'].forEach(function (name) {
    document.addEventListener(name, function (event) {
      if (!event.target.closest || !event.target.closest('[data-upload]')) {
        event.preventDefault();
      }
    });
  });
})();
