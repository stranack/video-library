# Video Library for Roku

A private Roku channel for the video site. It signs in with the site's address and the family password (or the admin password), shows the same shelves (Continue watching, then Movies, TV and Documentaries), lists a show's episodes, and plays them, starting where you stopped and going on to the next episode. Like the website, it streams straight from Dropbox.

It's a private channel: you install it on your own Roku in developer mode ("sideloading"). It isn't in the Roku Channel Store, and nobody else can find it.

## What the Roku can play

Only videos the site can already play are listed: .mp4 (and .m4v, .mov) files. Roku's [streaming specifications](https://developer.roku.com/dev/docs/media) list H.264 (main and high profiles, levels 4.1 and 4.2, up to 1920×1080 and 10 Mbps) with AAC sound, which is what `tools/convert_videos.py` makes. Shows still in .avi or DVD form appear once they've been converted.

Subtitles: `.srt` files next to a video are offered (Roku reads sideloaded `.srt`, not WebVTT). Turn them on with the * button during playback.

## Install it on your Roku

These steps follow Roku's [developer setup guide](https://developer.roku.com/dev/docs/developer-setup). Roku asks you to enrol in its (free) developer program first.

1. **Make the channel file.** On a computer with this repository, run `roku/make_zip.sh`. It writes `roku/video-library-roku.zip`.
2. **Turn on developer mode.** With the Roku remote, press **Home 3 times, Up 2 times, then Right, Left, Right, Left, Right**. A developer settings screen appears with an address like `http://192.168.1.23`. Write it down, choose **Enable installer and restart**, accept the licence, and set a password. The Roku restarts.
3. **Upload the channel.** On a computer on the same home network, open that address in a browser. Sign in with the user name `rokudev` and the password from step 2. Click **Upload**, choose `video-library-roku.zip`, then **Install**.
4. The channel opens on the TV. Enter the site's address (it starts filled in as `https://stranack.ca/videos`) and the family password. The Roku remembers both.

A Roku in developer mode holds one sideloaded channel at a time; installing another replaces it. To update this one, make a new zip and upload it the same way.

## Using it

The channel follows the website, so it gets the same features.

- The first card on each shelf, **See all**, opens the whole section as a full page of posters (8 across, 3 rows at a time). There, **\*** sorts A to Z or by recently added, picks a genre, and (signed in as admin) shows only titles not watched yet. The channel opens on the Movies page (or the first section with something in it while Movies is empty); **Back** from there shows the home shelves with Continue watching. The options menu (**\***) lists **Browse Movies**, **Browse TV** and **Browse Documentaries** to jump straight to a section's page, and **Home shelves**, and **Browse by genre** opens the same kind of page for a genre.
- **OK** on a poster opens the title's page: its year, Rotten Tomatoes score (when it has one), description, genres, director and cast, and its videos (a film has one **Play** line). Picking a video plays it.
- Below the videos, **More with …** lists every title with that person, as on the website's person pages.
- **Back** goes back one step: from the player, a list or a title page.
- **\*** (options): **Search** (titles, directors and actors), **Browse by genre**, **Reload the library**, **Sign out**.
- Each Roku remembers its own place in each video, separately from the website.
- Changing the family password on the site signs the Roku out; it asks for the new one.

**Signed in with the admin password**, the Roku also does what the website's admin does: a title page has **Mark as watched / unwatched** and **Remove from library**, finishing a title's last video marks it watched, watched titles show a full bar under their poster, and options has **Not watched yet**. These are the same marks as on the website.

## Not tested on a Roku yet

This was written against Roku's documentation and sample channels and checked with the BrighterScript compiler, but it hasn't run on a real Roku. If something looks wrong, the Roku's debug console helps: `telnet ROKU_ADDRESS 8085` from a computer on the same network shows errors as they happen.
