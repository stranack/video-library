# Video Library

A small PHP site that turns the video folders in a Dropbox account into a family streaming library: posters, shows with their seasons and episodes, a player that remembers where you stopped, and the next episode when one ends. It runs on ordinary shared hosting (Bluehost here, at stranack.ca/videos) beside the [book catalogue](https://github.com/stranack/calibre-web-catalogue), and uses the same look.

The videos never pass through the web server. The site asks Dropbox for a temporary link to the file, and the viewer's browser (or the Roku) streams straight from Dropbox. Seeking works, because Dropbox's links answer byte-range requests.

The site only reads Dropbox. It never changes, moves or deletes anything there.

## Features

- A family password: everyone who knows it can watch; nobody else can see anything
- Home page with **Continue watching**, **Recently added**, and a shelf for each folder (Movies, TV, Documentaries)
- A page for each show or film: poster, seasons and episodes, and a **Play** button that resumes where you left off or moves on to the next episode
- A player with resume, subtitles (.srt files beside the video), keyboard keys (Space or K to pause, ← → to skip 10 seconds, F for full screen, N for next) and the next episode after a 10-second countdown
- Search across titles and episode names
- Light and dark themes, and layouts that work on a phone
- An admin page to connect Dropbox, run a sync, and see which videos still need converting
- Descriptions, genres (with a genre filter on each section), director, creators, main cast (searchable, with a page per person) and episode summaries from TVmaze and TMDB, plus cover art for titles without a picture in Dropbox, with a page to fix wrong matches
- Rotten Tomatoes scores from OMDb, on the title page and the Roku
- A JSON interface (`api.php`) for the Roku channel

What's been watched is remembered in each browser, so each person's phone or laptop keeps its own place.

## How folders become titles

Each folder listed under `sections` in `config.php` is a shelf. Inside it:

```
TV/
  Yes Minister/                         ← a show
    Season 1/                           ← "Season 1" (or "Series 1") makes a season
      S1E1 Yes Minister - Open government.mp4
    poster.jpg                          ← its poster
Documentaries/
  Civilisation (1969)/                  ← "(1969)" shows as the year
    Disc 1/VIDEO_TS/VTS_01_1.VOB ...    ← a DVD rip: one video per title set
  Ram Dass - Becoming Nobody (2019).mp4 ← a loose video is a title of its own
  Ram Dass - Becoming Nobody (2019).jpg ←   and an image with the same name is its poster
```

- **Episodes**: every video inside a title's folder, at any depth. `S2E7`, `2x07`, `s25e03p01` (part 1) or `Episode 7` in the file name give the season and episode; the show's name and things like `720p HDTV XviD` are dropped from what's shown.
- **Groups**: without season numbers, subfolders (`Disc 1`, `Extras`) become groups. A number at the start of a folder name sets the order and isn't shown: `07 - Sylvester McCoy` appears as **Sylvester McCoy**.
- **Posters**: an image in the title's folder. `poster`, `folder`, `front` or `cover` in the name wins; `back` and `full` lose. Images over 20 MB are skipped, because Dropbox won't make thumbnails of them. The conversion script makes a `still.jpg` (a frame from the video) for titles that have none; cover art from TVmaze/TMDB is shown in preference to a still.
- Hidden folders (`.AppleDouble` and others starting with a dot) are ignored.

Renaming or moving files in Dropbox changes the site at the next sync. Where you've watched up to is tied to the file, so a renamed episode starts again from the beginning.

## Video formats and the conversion script

Browsers play **.mp4**, **.m4v**, **.webm** and most **.mov** files. They don't play **.avi**, DVD **.vob** files, **.wmv** or **.mpg**, and **.mkv** works in some browsers only. The site lists those as "Not converted yet", and the admin page counts them.

`tools/convert_videos.py` fixes that. Run it on your own computer, on the Dropbox folders:

```
python3 tools/convert_videos.py ~/Dropbox/TV ~/Dropbox/Documentaries ~/Dropbox/Movies --dry-run
python3 tools/convert_videos.py ~/Dropbox/TV ~/Dropbox/Documentaries ~/Dropbox/Movies
```

`--dry-run` lists what it would do. Without it, it writes an .mp4 (H.264 picture, AAC sound) beside each original, with the same name, and a `still.jpg` for titles that have no picture. Dropbox uploads them, and at the next sync the site plays the .mp4 in place of the original. Files that already have an .mp4 beside them are skipped, so you can stop it (Ctrl+C) and run it again later.

- It needs [ffmpeg](https://ffmpeg.org) (on a Mac: `brew install ffmpeg`) and Python 3.
- Files whose picture is already H.264 (common in .mkv) are copied, which takes seconds. Older .avi files (DivX/Xvid) and DVDs are re-encoded, which takes much longer; how long depends on your computer, so try one show first. Interlaced DVD video is de-interlaced.
- Text subtitles inside an .mkv are saved as an .srt beside the new file, which the site then offers.
- Each new file is checked against the original's length before it's kept.
- **Space**: the originals are kept unless you add `--delete-originals`. Keeping both uses more Dropbox space. Re-encoded files are often smaller than old .avi files, but not always. With `--delete-originals`, each original is deleted only after its .mp4 has been checked; deleted files go to Dropbox's deleted files, where they can be restored for a time that depends on your plan.
- `--quality` sets the re-encoding quality: 18 is better and bigger, 26 smaller; the default is 21.
- New files are written in your temp folder first and moved into Dropbox only when finished, so Dropbox never uploads half a file.

## Requirements

- PHP 8.0 or newer with the `curl`, `gd`, `json` and `mbstring` extensions, all standard on shared hosts
- Apache or LiteSpeed with `.htaccess` support, which keeps the settings and data folders private
- A cron job, or a free web cron service, to run the hourly sync
- https, for the Roku channel and so passwords aren't sent in the clear

## Setup

### 1. A Dropbox app

You can reuse the Dropbox app made for the book catalogue: it already has the two permissions needed. Each site connects separately and keeps its own token.

To make a new one: go to <https://www.dropbox.com/developers/apps>, click **Create app**, choose **Scoped access** and **Full Dropbox**, and give it a name. On the **Permissions** tab tick **files.metadata.read** and **files.content.read**, then **Submit**. Note the **App key** and **App secret** on the **Settings** tab.

### 2. Put the files on the server

**By hand**: copy the `videos` folder into your web space as `public_html/videos` (zip it, upload in cPanel's **File Manager**, **Extract**, with **Show Hidden Files** on so the `.htaccess` files come too).

**Or let GitHub do it** (updates go live by themselves after that). The repository is public, so cPanel can read it without a key:

1. In cPanel, open **Git Version Control → Create**, turn on **Clone a Repository**, and clone `https://github.com/stranack/video-library.git` into `/home3/stranack/repositories/video-library`.
2. In cPanel, open **Manage API Tokens** and create a token (or reuse the book catalogue's). In this repository on GitHub, add it under **Settings → Secrets and variables → Actions** as `BLUEHOST_CPANEL_API_TOKEN`.
3. In GitHub, open **Actions → Deploy to Bluehost → Run workflow**. It copies `videos/` to `public_html/videos`.

The paths are in `.cpanel.yml` and `.github/workflows/deploy.yml`; change them there if yours differ. Deploys never touch `config.php`, `data/` or `posters/`.

### 3. Settings

In `videos/app/`, copy `config.sample.php` to `config.php` and set:

- `admin_password`: a long password for the admin page.
- `family_password`: what the family types to watch.
- `dropbox_app_key` and `dropbox_app_secret`: from step 1.
- `sections`: the Dropbox folders and their names. The defaults are `/Movies`, `/TV` and `/Documentaries`. A folder that doesn't exist yet shows as "Coming soon".
- `timezone`: for example `America/Toronto`.

### 4. Connect Dropbox and sync

1. Visit `videos/admin.php` and sign in with the admin password.
2. Under **Dropbox**, open the permission page, click **Allow**, and paste the code into the admin page.
3. Click **Sync now**. It reads the folders and fetches posters 25 at a time, carrying on by itself until they're all in.

### 5. Hourly updates

In cPanel, open **Cron Jobs**, choose **Once Per Hour**, and paste the command the admin page shows:

```
php -q /home3/stranack/public_html/videos/app/sync.php --quiet
```

If you can't use cron, set a random `cron_key` in `config.php` and point a web cron service at the `cron.php?key=...` address the admin page shows.

## Privacy

- Every page, poster, subtitle and stream link needs the family password (or the admin password). Browsers stay signed in for `remember_days` (a year by default). Changing the family password signs out every browser and the Roku.
- Pages ask search engines not to index them.
- `app/`, `data/` and `posters/` are blocked from the web by `.htaccess`. The Dropbox token is in `data/`.
- A Dropbox temporary link works for anyone who has it, for four hours. The site only hands links to signed-in viewers, but a viewer could copy one out of the browser and share it during those hours.
- Dropbox's documentation for temporary links says they're meant for streaming file content, and also that the link "should not be used to display content directly in the browser". Playing them in a `<video>` element works and is common, but it's worth knowing Dropbox doesn't promise it.

## Descriptions, genres and cover art

Each sync looks every title up and keeps a close match. The match gives the title its description and genres, and episode summaries where the TV listings have them. It also gives cover art, but a picture in the title's Dropbox folder (`poster.jpg`, `folder.jpg`, `cover.jpg` and so on) always comes first, except a frame the conversion script grabbed from the video (`still.jpg`, or the `poster.jpg` files it made before 18 December 2026): found cover art is shown in place of those.

Episodes are matched by name, since DVD numbering often differs from the TV listings; a file named only by number ("S01E03") is matched by season and episode, and then also takes the episode's real name.


- **TV shows** try [TVmaze](https://www.tvmaze.com/api) first. It needs no key; its data is licensed CC BY-SA and asks for a link back, which the title page and footer give.
- **Films and documentaries** use [TMDB](https://developer.themoviedb.org/docs). It needs a free account: on themoviedb.org open **Settings → API**, then paste the **API Read Access Token** (or the shorter API key) into `tmdb_token` in `config.php`. TMDB is free for non-commercial use as long as it's credited; the footer carries the credit and the notice TMDB asks for. To show TMDB's logo too, download one of the approved logos from [themoviedb.org/about/logos-attribution](https://www.themoviedb.org/about/logos-attribution) and save it as `assets/tmdb-logo.svg`.

Only close name matches are kept (and the year must agree when both sides have one), so some titles will have none and a few may be wrong. **Admin → Review matches** (`art.php`) lists titles with no match and the automatic matches; open one to search both services and pick a picture, or to turn art off for it. A choice made there is never replaced by a later sync. Every matched title shows under the match's name on the site and the Roku (the Dropbox folder keeps its own name, which the review page shows beside it); turning a title's match off goes back to the folder's name. Titles with nothing found are looked up again after 14 days, or straight away once a TMDB key is added. Set `cover_art_lookup` to `false` to switch it off.

The matches, descriptions and genres are in `data/art.json`, episode lists in `data/meta/`, and the pictures in `posters/art-*.jpg`. The Roku channel shows the description and genres (and each episode's summary) under a show's episode list.

## Rotten Tomatoes scores

With a free [OMDb](https://www.omdbapi.com/) key in `omdb_key` in `config.php` (get one at omdbapi.com/apikey.aspx and click the activation link in the email), each sync looks up the Rotten Tomatoes critics score of matched titles. OMDb finds a title by its IMDb ID, which comes from the title's TVmaze or TMDB match, and reports the score in its `Ratings` list. Free keys allow 1,000 requests a day, so each sync asks about at most 40 titles and stops at 900 a day; scores are checked again every 30 days. Many TV shows and documentaries have no score, and then nothing is shown. **Admin** shows how many have a score and today's OMDb count. OMDb's content is licensed CC BY-NC 4.0; the footer credits it. On the title page the score links to the film's Rotten Tomatoes page (OMDb's `tomatoURL` when it gives one, otherwise a Rotten Tomatoes search for the name). The score also shows in `api.php`'s catalogue (`rt_score`) and on the Roku.

## Watched

As in the book library, the admin's own **watched** list is kept on the server (`data/watched.json`), so every device signed in as admin sees it. A title page has **Mark as watched** / **Mark as unwatched**; finishing the last video of a title marks it automatically. Watched titles get a ✓ under their poster, and each section has a **Watched** filter. Family viewers don't see these marks; they keep their own per-device episode progress.

## Removing a title

Signed in as admin, a title's page has a **Remove** button. It takes the title off the site and the Roku, and it stays off after syncs; nothing in Dropbox is touched. **Admin → Review matches → Removed from library** lists removed titles with a **Restore** button. The list is kept in `data/hidden.json`.

## The Roku channel

The `roku/` folder holds a private Roku channel; [roku/README.md](roku/README.md) explains how to install it. The channel signs in with the site's address and the family password, then uses `api.php`:

| Request | Answer |
|---|---|
| `POST api.php?action=login` with `password` | `{"key": "..."}` |
| `GET api.php?action=catalogue` | sections, titles (with poster addresses) and their playable videos |
| `GET api.php?action=stream&v=VIDEO_ID` | `{"url": "...", "expires_in": seconds}` |
| `POST api.php?action=watched` with `t`, `watched` (admin key) | marks a title watched or not |
| `POST api.php?action=hide` with `t` (admin key) | removes a title from the library |

Send the key as an `X-Video-Key` header (or `key=` in the address). Subtitle addresses in the catalogue serve the original `.srt`, which is what Roku reads. Only videos that are already .mp4 (or another playable type) are listed, since the Roku can't play the rest either.

## Other sources

Set `local_library_path` in `config.php` to read folders on the server itself instead of Dropbox; each section's path is then a folder inside it. `local.php` then serves the videos, with seeking. This is also how the site is tested.

## Troubleshooting

**The sign-in page says the library isn't open yet.** `family_password` is missing, still the sample value, or shorter than 4 characters.

**"Dropbox rejected the code."** Codes expire after a few minutes and work once. Open the permission page again.

**"missing_scope".** The Dropbox app is missing a permission. Tick both, **Submit**, then disconnect and reconnect on the admin page.

**A video says this browser can't play it.** Its file type is fine but what's inside isn't (for example an .mp4 with HEVC/H.265 picture, which many browsers can't play). Run the conversion script on it after renaming the original to .mkv, or open it in Dropbox from the episode list (shown to the owner only).

**A converted video doesn't appear.** Dropbox has to finish uploading it first; then wait for the next hourly sync, or click **Sync now**.

## Licence

Released under the [MIT Licence](LICENSE).
