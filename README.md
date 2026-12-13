# RouteTracker

A driver app (installable PWA for Android and iOS) that records truck stops as a CSV route, plus a dispatcher dashboard that shows every truck's last known position.

Everything in this folder is static files plus one PHP relay. There is no build step.

```
routetracker/
  index.html            Landing page: choose Driver or Operator
  routetracker.html     Driver app (Android / iOS / desktop)
  dashboard.html        Dispatcher dashboard
  help.html             Instructions for drivers and dispatchers
  DEMO.html             Iframe wrapper that embeds the landing page
  api.php               Relay: drivers POST positions, dispatcher GETs them
  tracker.webmanifest   PWA manifest (install to home screen)
  sw.js                 Service worker (offline app shell)
  vendor/               Leaflet 1.9.4 (local, no CDN needed)
  icons/                App icons (192–1024, maskable)
  favicon.png           Browser tab icon
  RouteTracker.apk      Android app (Trusted Web Activity; built from ../android-twa)
  data/                 Created by api.php on first report (trucks.json)
  secret.txt            Optional. Create it to require a relay key.
```

## Run it locally

```sh
cd routetracker
php -S 127.0.0.1:8080
```

Open http://127.0.0.1:8080/index.html and pick Driver (routetracker.html) or Operator (dashboard.html). Chrome will ask for location permission; use DevTools → Sensors → Location to simulate movement when testing.

## Deploy

Upload the whole `routetracker` folder into any web root served by Apache or LiteSpeed with PHP 8, for example as `/routetracker/` under a domain. Every internal link is relative, so the same folder works unchanged on any domain and at any path.

When copying the folder to another host, leave out `data/` (it holds live positions) and `secret.txt` (the relay key); the relay recreates its store on first report and each host should have its own key.

1. `api.php` must be executable by PHP, and the `routetracker` folder writable so it can create `data/trucks.json`. It also writes `data/.htaccess` to block direct browsing of positions.
2. cPanel hosts often default to an old PHP. If `api.php` returns a 500 or parse error there, add `AddHandler application/x-httpd-alt-php81 .php` inside `routetracker/.htaccess` (or select PHP 8.1 in cPanel's MultiPHP/PHP Selector).
3. For a private relay, create `routetracker/secret.txt` containing a shared key (any long random string; the bundled `.htaccess` blocks it and `data/` from being served over HTTP). Then:
   - In the driver app: Settings → Relay key.
   - In the dispatcher: the Key button.
4. HTTPS is required for GPS. Browsers only expose location on `https://` or `localhost`, so whichever domain hosts the app must terminate TLS.

If PHP cannot write to `data/`, the relay returns a clear `storage` error instead of silently failing.

## Driver app

- First launch asks for the Truck Name. It is remembered and editable in Settings.
- **Start** begins recording. **End** stops, offers the CSV export (share sheet, download, copy), and shows Google/Apple Maps route links.
- **Pause / Resume** suspends and restarts automatic recording.
- **Capture** records the current location immediately, regardless of the 10-second rule.
- While a run is active, the app broadcasts its last known position to the relay every 60 seconds, so the board keeps tracking the truck between stops.
- **Camera** takes a picture and offers cloud upload; the photo is named `Truck Name - Day - YYYY-MM-DD-HH-MM.jpg` (device default extension preserved).
- Every button plays a short synthesized sound (toggle in Settings).

### Recording rule

A stop is written only when all of these are true:

- Start was pressed and the run has not ended.
- Pause is not active.
- A Capture button press was requested, **or** the device has been stationary for 10 or more seconds after having moved.

After a stop is recorded, the app waits until you move again (more than the movement threshold, scaled by GPS accuracy) and then stop for 10 seconds. It will not write a string of near-duplicate points while parked.

The phone must keep the screen on and the browser in the foreground for continuous GPS. The app requests a screen wake lock and warns when the page is hidden; mobile browsers suspend geolocation in the background. This is a browser platform limit, not something a web app can bypass.

### CSV

`Truck Name - Wednesday - 2026-12-10-14-32.csv`

Columns: `Timestamp,Latitude,Longitude,Address,Source,Accuracy (m),Speed (m/s)`. The file has a UTF-8 BOM and CRLF line endings so Excel opens it cleanly.

The requested file name contained `/` separators, which are illegal in file names on Android, iOS and Windows. The app uses dashes in the same order (`YYYY-MM-DD-HH-MM`). The CSV content is exactly as specified.

### Cloud photos

The Photo button opens the same kind of provider picker used by the weblinks sync modal (Google Drive, OneDrive, Dropbox, iCloud Drive, pCloud, Proton Drive, local folder). On desktop Chromium, "Local folder" uses the File System Access API and writes directly into the chosen folder, remembered in IndexedDB.

On Android/iOS the File System Access API is not available, so the app falls back to the system share sheet — you can send the photo to Drive, OneDrive, Photos, email, etc. The app labels that fallback honestly rather than pretending it wrote to a folder.

## Dispatcher dashboard

Open `dashboard.html` next to `api.php`.

- Polls the relay every 5 seconds (pauses when the tab is hidden; Auto toggles it).
- Draws each truck as a labeled pin with its Truck Name above it, a status color, and its trail.
- A truck that stopped, or stopped reporting, keeps its pin and shows its name with the time of its last broadcast above the icon.
- Sidebar cards show status, last-seen time, address, speed, accuracy and coordinates, with **Center** and **Google Maps** actions.
- **Fit** zooms to all trucks; the search box filters trucks.
- **Load CSV** plots a route exported by a driver (filename becomes the truck name; last row is the current position).
- With no trucks reporting, the board offers **Show demo trucks** to preview the layout without a relay.
- **Key** stores the relay key in this browser only.

### Map

The default map is Esri World Imagery satellite with place labels — free and keyless. To use Google Maps as the base:

1. Create a Google Maps JavaScript API key in Google Cloud Console (billing enabled).
2. Restrict it to the domain that hosts the app.
3. Press **Google** in the dashboard and paste the key.

The key is stored in localStorage and inserted at page load. If Google rejects it (`gm_authFailure`), the page clears the key and falls back to the Esri map. Every truck still has a direct "Google Maps" link, so navigation never depends on the key.

### Privacy

Live truck positions are sensitive. Run with `secret.txt` set and share the URL/key only with dispatch staff. The page is marked `noindex, nofollow` and the relay sends `Cache-Control: no-store`. Positions expire from the relay after 7 days, trails after 12 hours, and at most 240 trail points are kept per truck.

## Android app file

`RouteTracker.apk` is a Trusted Web Activity — a signed shell that opens this site full-screen in Chrome. Install it by opening the file on the phone and allowing "Install unknown apps", or `adb install -r RouteTracker.apk`.

It always opens the radius.center copy of the site, so changes to the web app appear in the installed app automatically (other domains host only the web version). Rebuild the APK only when the start page, app name, icons or package details change: run `../android-twa/build-app.sh` (see `../android-twa/README-ANDROID.md`) and upload the new `RouteTracker.apk` here. `https://radius.center/.well-known/assetlinks.json` ties the app to `center.radius.routetracker` and the signing certificate.

iOS cannot install app files from a website; Safari → Share → Add to Home Screen installs the same PWA instead.

## Troubleshooting

- **"Relay unreachable"** — `api.php` is not next to the page, PHP is not running, or a redirect dropped the POST. Check `routetracker/api.php` loads directly in a browser.
- **"Key needed" (401)** — `secret.txt` exists. Enter the same key in the dashboard or driver Settings. For requests made by scripts, send it as `?key=` or the `X-RouteTracker-Key` header.
- **No GPS prompt** — the page is on `http://` (not localhost). Use HTTPS.
- **Truck stays stale** — the phone browser is backgrounded, the screen locked, or the relay URL/key in Settings is wrong. The app shows `Dispatcher link: connected / not reachable` in its footer.
- **CSV won't open in Excel with accents** — the file is UTF-8 with BOM; use Data → From Text if your Excel version still misreads it.
