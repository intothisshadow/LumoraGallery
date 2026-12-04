# Visitor Stats Plugin

A Jetpack-style traffic overview for Lumora Gallery: a daily pageview chart, top images, top albums, top referrers, and views by country on their own admin page, plus a compact "Last 7 Days" widget on the Dashboard.

This is a **feature plugin** — it extends the gallery without modifying any core file. It ships disabled by default; enable it from **Admin → Plugins**.

## What it tracks

One row per pageview: the page type (site, category, album, or image), the relevant item, a SHA-256 hash of the visitor's IP (never the raw address), the referring host only (never a full URL or query string), and, once you have imported country data, a two-letter country code. The country is looked up on your own server while the view is logged; the address is not stored or sent anywhere for it. Common bot/crawler traffic is excluded. Rows older than 90 days are pruned automatically.

## Views by country

Country statistics need MaxMind's free GeoLite2 Country data, which Lumora neither includes nor downloads.

1. [Sign up for a free MaxMind account](https://www.maxmind.com/en/geolite2/signup) and download **GeoLite2 Country** in **CSV** format.
2. Open **Visitor Stats → Country Data** (administrators only) and import it in one of three ways:
   - **From a file on the server** (best for hosts with a small upload limit): upload the ZIP by FTP or your host's file manager, preferably outside your public web folder, and type its full path. A folder holding `GeoLite2-Country-Blocks-IPv4.csv` and `GeoLite2-Country-Locations-en.csv` works too. **Discover GeoLite2 download** looks for a `GeoLite2*.zip` beside your gallery folder and one level into the folders next to it, and fills in the path.
   - **Upload the ZIP.**
   - **Upload the two CSV files.**
3. The import runs in batches and continues by itself (without JavaScript, press **Continue** until it is done). Data already loaded stays in use until the new import finishes.

Only views logged after an import get a country; earlier ones cannot be filled in. IPv6 addresses are not matched. If your gallery sits behind a proxy or CDN, countries are only right when your server receives the visitor's real address.

MaxMind updates the data regularly. Lumora does not check for new releases, but reminds administrators once an import is more than six months old. **Remove the country data** deletes it. Your use of the data is governed by [MaxMind's GeoLite2 licence](https://www.maxmind.com/en/geolite2/eula), which includes its own attribution and update requirements. This product includes GeoLite2 data created by MaxMind, available from [https://www.maxmind.com](https://www.maxmind.com).

## Disabling

Turn it off from **Admin → Plugins** — this stops it running immediately but leaves its collected data in place, so re-enabling later picks up right where it left off. Deleting the plugin removes its files and keeps the data, unless you tick **Also delete the plugin's data** in the confirmation: that drops the pageview log and removes the imported country data.

---

**Building or modifying plugins?** See [`docs/ARCHITECTURE.md`](../../docs/ARCHITECTURE.md#plugin-system) for the hook API this plugin is built on.
