<script>
    window.PGS_HAS_EMPLOYEE = <?php echo $hasEmployee ? 'true' : 'false'; ?>;
    window.PGS_CLOCK_STATUS = <?php echo json_encode($btnStatus); ?>;
    (() => {
      const timezone = 'America/New_York';
      const serverEpochMs = <?= $serverNow->getTimestamp() * 1000 ?>;
      const pageStartedAt = performance.now();
      const button = document.getElementById('btn-send');
      const coordinates = document.getElementById('coords');
      const dateField = document.getElementById('fecha');
      const locationStatus = document.getElementById('rt-location-status');
      const locationTargetMeters = 10;
      const locationDeadlineMs = 15000;
      let locating = false;

      const localTime = new Intl.DateTimeFormat('en-CA', {
        timeZone: timezone, calendar: 'gregory', numberingSystem: 'latn',
        year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'
      });
      const localDate = new Intl.DateTimeFormat('en-US', {
        timeZone: timezone, weekday: 'long', month: 'long'
      });

      function getOrlandoTime() {
        const now = new Date(serverEpochMs + performance.now() - pageStartedAt);
        const parts = Object.fromEntries(localTime.formatToParts(now).map(({type, value}) => [type, value]));
        return {
          now,
          parts,
          timestamp: parts.year + '-' + parts.month + '-' + parts.day + ' ' +
            parts.hour + ':' + parts.minute + ':' + parts.second
        };
      }

      function refreshClock() {
        const {now, parts} = getOrlandoTime();
        const dateParts = Object.fromEntries(localDate.formatToParts(now).map(({type, value}) => [type, value]));
        const hour = Number(parts.hour);
        const clock = {
          diaSemana: dateParts.weekday, dia: parts.day, mes: dateParts.month, year: parts.year,
          horas: String(hour % 12 || 12).padStart(2, '0'), minutos: parts.minute,
          segundos: parts.second, ampm: hour < 12 ? 'AM' : 'PM'
        };
        for (const [id, value] of Object.entries(clock)) {
          document.getElementById(id).textContent = value;
        }
      }

      function locate() {
        return new Promise((resolve, reject) => {
          const gps = navigator.geolocation;
          if (!gps || window.isSecureContext === false) {
            reject(new Error('Open this page over HTTPS to use location.'));
            return;
          }

          let best = null;
          let watchId;
          let finished = false;
          const deadline = setTimeout(() => finish(), locationDeadlineMs);

          function finish(message) {
            if (finished) return;
            finished = true;
            clearTimeout(deadline);
            if (watchId !== undefined) gps.clearWatch(watchId);
            if (message) reject(new Error(message));
            else if (best) resolve(best);
            else reject(new Error('Location unavailable. Turn on precise location and try again.'));
          }

          try {
            watchId = gps.watchPosition(({coords}) => {
              if (finished) return;
              const {latitude, longitude, accuracy} = coords;
              if (![latitude, longitude, accuracy].every(Number.isFinite) ||
                  Math.abs(latitude) > 90 || Math.abs(longitude) > 180 || accuracy <= 0) return;

              if (!best || accuracy < best.accuracy) {
                best = coords;
                locationStatus.textContent = 'Improving location… current accuracy ±' + Math.ceil(accuracy) + ' m.';
              }
              if (best.accuracy <= locationTargetMeters) finish();
            }, (error) => {
              if (error.code === 1) finish('Allow location access and turn on precise location, then try again.');
            }, {enableHighAccuracy: true, maximumAge: 0, timeout: locationDeadlineMs});
            if (finished) gps.clearWatch(watchId);
          } catch {
            finish('Location could not be started. Check your browser settings and try again.');
          }
        });
      }

      button.addEventListener('click', async () => {
        if (button.disabled || locating || !window.PGS_HAS_EMPLOYEE) return;
        locating = true;
        button.disabled = true;
        coordinates.value = '';
        const timeAtTap = getOrlandoTime().timestamp;
        locationStatus.textContent = 'Getting your precise location…';

        try {
          const {latitude, longitude, accuracy} = await locate();
          coordinates.value = latitude + ',' + longitude;
          dateField.value = timeAtTap;
          locationStatus.textContent = 'Location captured · estimated accuracy ±' + Math.ceil(accuracy) + ' m.';
          button.disabled = false;
          await RELOJENTRADASALIDA.validate();
        } catch (error) {
          button.disabled = false;
          coordinates.value = '';
          locationStatus.textContent = error.message || 'Could not record attendance. Please try again.';
        } finally {
          locating = false;
        }
      });

      refreshClock();
      setInterval(refreshClock, 1000);
    })();
  </script>