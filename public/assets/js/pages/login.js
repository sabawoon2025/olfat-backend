/**
 * Login: email + province + password.
 * First successful login claims the province for that user only.
 */
(function (global) {
  'use strict';

  var loginOptionsData = { locations: [], users: [] };

  function showServerError(message) {
    var box = document.getElementById('login-server-error');
    var text = document.getElementById('login-server-error-text');
    if (!box) {
      return;
    }
    if (text) {
      text.textContent = message || '';
    } else {
      box.textContent = message;
    }
    box.hidden = !message;
  }

  function goToDashboard() {
    global.location.href = (global.MBMS_NAV && global.MBMS_NAV.asset)
      ? global.MBMS_NAV.asset('index.html')
      : '../index.html';
  }

  function fillLocations() {
    var select = document.getElementById('location_id');
    if (!select) {
      return;
    }
    var previous = select.value;
    select.innerHTML = '';
    var placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = 'Select province';
    select.appendChild(placeholder);

    (loginOptionsData.locations || []).forEach(function (row) {
      var option = document.createElement('option');
      option.value = String(row.id);
      if (row.available) {
        option.textContent = row.name;
      } else {
        var claimed = row.claimed_by && row.claimed_by.name;
        option.textContent = row.name + ' (taken' + (claimed ? ': ' + claimed : '') + ')';
      }
      // Keep all provinces selectable; Laravel enforces ownership on login.
      option.disabled = false;
      select.appendChild(option);
    });

    if (previous) {
      select.value = previous;
      if (select.value !== previous) {
        select.value = '';
      }
    } else {
      select.value = '';
    }
  }

  function setSelectsReady(ready) {
    var locationSelect = document.getElementById('location_id');
    if (locationSelect) {
      locationSelect.disabled = !ready;
    }
  }

  function loadOptions() {
    var locationSelect = document.getElementById('location_id');
    if (!locationSelect || !global.MBMS_AUTH || !global.MBMS_AUTH.loginOptions) {
      return Promise.resolve();
    }

    setSelectsReady(false);

    return global.MBMS_AUTH.loginOptions().then(function (data) {
      loginOptionsData = {
        locations: data.locations || [],
        users: data.users || []
      };
      fillLocations();
      setSelectsReady(true);
    }).catch(function (error) {
      loginOptionsData = { locations: [], users: [] };
      fillLocations();
      setSelectsReady(true);
      showServerError(
        global.MBMS_UTILS.getErrorMessage(error, 'Unable to load login options from the server.')
      );
    });
  }

  global.MBMS_PAGE = {
    title: 'Sign in',
    onReady: function () {
      var form = document.getElementById('login-form');
      var toggle = document.getElementById('toggle-password');
      var password = document.getElementById('password');

      loadOptions();

      if (toggle && password) {
        var toggleIcon = document.getElementById('toggle-password-icon');
        toggle.addEventListener('click', function () {
          var hidden = password.type === 'password';
          password.type = hidden ? 'text' : 'password';
          if (toggleIcon) {
            toggleIcon.className = hidden ? 'bi bi-eye-slash' : 'bi bi-eye';
          }
          toggle.setAttribute('aria-label', hidden ? 'Hide password' : 'Show password');
        });
      }

      if (global.MBMS_PASSWORD_RESET && typeof global.MBMS_PASSWORD_RESET.bind === 'function') {
        global.MBMS_PASSWORD_RESET.bind();
      }

      if (!form) {
        return;
      }

      global.MBMS_UI.bindForm(form, {
        silentErrors: true,
        onSubmit: function (values) {
          showServerError('');
          var locationId = values.location_id
            || (document.getElementById('location_id') || {}).value
            || '';
          if (!locationId) {
            showServerError('Choose your province.');
            return;
          }
          return global.MBMS_AUTH.login({
            email: values.email,
            password: values.password,
            location_id: Number(locationId)
          }).then(function (result) {
            if (!result.token) {
              showServerError('The server responded, but no token field was found. Confirm the Laravel login response shape.');
              return;
            }
            goToDashboard();
          });
        },
        onError: function (error) {
          var message = global.MBMS_UTILS.getErrorMessage(
            error,
            'Unable to sign in. The authentication API is not connected yet.'
          );
          showServerError(message);
          loadOptions();
        }
      });
    }
  };
})(window);
