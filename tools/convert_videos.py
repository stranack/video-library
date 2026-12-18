#!/usr/bin/env python3
r"""
Make web-playable .mp4 copies of videos that browsers (and Roku) can't play.

Run it on your own computer, on the Dropbox folders the video site reads:

    python3 convert_videos.py ~/Dropbox/TV ~/Dropbox/Documentaries ~/Dropbox/Movies

On Windows (PowerShell), the same with py and your Dropbox folder:

    py convert_videos.py "$HOME\Dropbox\TV" "$HOME\Dropbox\Documentaries"

For every .avi, .mkv, .wmv, .mpg, .flv (and similar) file, and every DVD
folder (VIDEO_TS with VTS_01_1.VOB and so on), it writes an .mp4 with H.264
video and AAC sound beside the original, with the same name. Dropbox uploads
the new file, and the next sync of the site plays it in place of the
original. Files that already have an .mp4 beside them are skipped, so you
can stop the script and run it again later; it carries on where it left off.

It also makes a still.jpg for each show or film folder that has no picture
in it yet (or <video name>.still.jpg beside a loose video), from a frame a
little way into the first video. The site shows real cover art from TVmaze or
TMDB in preference to these stills; they're only used when nothing is found.

The originals are kept unless you add --delete-originals. They're then
deleted only after the new file has been checked, and Dropbox keeps deleted
files for a while (how long depends on your plan), so you can get them back.

--enhance is for poor-looking videos, best tried on one show with --only.
It re-encodes with ffmpeg's bwdif (deinterlace, when the source is
interlaced), hqdn3d (light noise reduction) and unsharp (gentle sharpening).
It also works on videos that are already .mp4: the original is moved into a
hidden ".originals" folder beside it (the site ignores hidden folders), and
the cleaned-up copy takes its place. Videos converted earlier from an .avi,
.mkv or DVD are redone from that original rather than from the .mp4. Each
video is enhanced once; a hidden ".enhanced.json" in its folder remembers
which. It can't add detail the original never had, and it takes about as
long as a normal conversion.

Needs Python 3.8 or later, and ffmpeg and ffprobe (https://ffmpeg.org; on a
Mac, `brew install ffmpeg`; on Windows, `winget install Gyan.FFmpeg`).

Options:
    --dry-run            list what would be done, change nothing
    --delete-originals   delete each original once its .mp4 checks out
    --no-posters         don't make still.jpg files
    --quality N          x264 quality, 18 (better, bigger) to 26 (smaller); default 21
    --only TEXT          only titles whose folder or file name contains TEXT,
                         for example --only "Shakespeare" to try one show first
    --enhance            also clean up the picture: deinterlace, light noise
                         reduction and a gentle sharpen (see below)
    --work-dir DIR       where to write files while they're being made
                         (default: your system's temp folder, outside Dropbox,
                         so Dropbox doesn't upload half-made files)
"""

import argparse
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
from pathlib import Path

CONVERT_EXTS = {'.avi', '.mkv', '.wmv', '.mpg', '.mpeg', '.flv', '.ts', '.m2ts', '.mts', '.3gp', '.divx', '.ogv'}
PLAYABLE_EXTS = {'.mp4', '.m4v', '.webm', '.mov'}
IMAGE_EXTS = {'.jpg', '.jpeg', '.png', '.gif', '.bmp', '.tif', '.tiff'}
MIN_DVD_SET_BYTES = 20 * 1024 * 1024  # smaller title sets are menus and logos (same rule as the site)
VTS_RE = re.compile(r'^VTS_(\d{2})_(\d+)\.VOB$', re.IGNORECASE)


def hidden(path, root):
    return any(p.startswith('.') or p in ('__MACOSX', '@eaDir') for p in path.relative_to(root).parts)


def probe(src):
    """Streams and duration of a file (or a concat: input), from ffprobe."""
    out = subprocess.run(
        ['ffprobe', '-v', 'error', '-analyzeduration', '100M', '-probesize', '100M',
         '-show_streams', '-show_format', '-of', 'json', src],
        capture_output=True, text=True)
    if out.returncode != 0:
        raise RuntimeError(out.stderr.strip() or 'ffprobe failed')
    return json.loads(out.stdout)


def duration_of(info):
    try:
        return float(info.get('format', {}).get('duration') or 0)
    except ValueError:
        return 0.0


# --enhance: denoise lightly, then sharpen gently. Kept mild on purpose: strong
# settings smear faces and make grain crawl.
ENHANCE_DENOISE = 'hqdn3d=2:1.5:4:3'
ENHANCE_SHARPEN = 'unsharp=5:5:0.6:5:5:0'
ENHANCED_LIST = '.enhanced.json'
ORIGINALS_DIR = '.originals'


def plan_command(src, dest, info, quality, is_dvd, enhance=False):
    """The ffmpeg command: copy what's already web-friendly, re-encode the rest."""
    streams = info.get('streams', [])
    video = next((s for s in streams if s.get('codec_type') == 'video' and s.get('disposition', {}).get('attached_pic') != 1), None)
    audio = next((s for s in streams if s.get('codec_type') == 'audio'), None)
    if video is None:
        raise RuntimeError('no video stream')

    v_ok = video.get('codec_name') == 'h264' and video.get('pix_fmt') in ('yuv420p', 'yuvj420p')
    a_ok = audio is None or audio.get('codec_name') in ('aac', 'mp3')
    interlaced = video.get('field_order') not in (None, '', 'progressive', 'unknown') or is_dvd

    cmd = ['ffmpeg', '-hide_banner', '-loglevel', 'error', '-stats', '-y',
           '-analyzeduration', '100M', '-probesize', '100M']
    if is_dvd:
        cmd += ['-fflags', '+genpts']
    cmd += ['-i', src, '-map', '0:v:0']
    if audio is not None:
        cmd += ['-map', '0:a:0']

    if v_ok and not interlaced and not enhance:
        cmd += ['-c:v', 'copy']
        how = 'copying the picture'
    else:
        vf = []
        if interlaced:
            vf.append('bwdif' if enhance else 'yadif')
        if enhance:
            vf.append(ENHANCE_DENOISE)
        # Square pixels and even sizes, which every player handles.
        vf.append("scale='trunc(iw*sar/2)*2':'trunc(ih/2)*2':flags=lanczos,setsar=1")
        if enhance:
            vf.append(ENHANCE_SHARPEN)
        cmd += ['-vf', ','.join(vf), '-c:v', 'libx264', '-preset', 'medium', '-crf', str(quality),
                '-pix_fmt', 'yuv420p', '-profile:v', 'high', '-level', '4.1']
        how = 're-encoding and cleaning up the picture' if enhance else 're-encoding the picture'
    if audio is not None:
        if a_ok and audio.get('codec_name') == 'aac':
            cmd += ['-c:a', 'copy']
        else:
            cmd += ['-c:a', 'aac', '-b:a', '160k', '-ac', '2']
    cmd += ['-sn', '-dn', '-map_metadata', '-1', '-movflags', '+faststart', dest]
    return cmd, how


def extract_subtitles(src, info, dest_srt):
    """A text subtitle track inside an .mkv, saved as .srt beside the new video."""
    for s in info.get('streams', []):
        if s.get('codec_type') == 'subtitle' and s.get('codec_name') in ('subrip', 'ass', 'ssa', 'mov_text', 'webvtt'):
            r = subprocess.run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', src,
                                '-map', '0:%d' % s['index'], '-c:s', 'srt', str(dest_srt)], capture_output=True)
            return r.returncode == 0
    return False


def make_poster(video, dest, seconds):
    at = max(1.0, seconds * 0.1) if seconds else 30.0
    r = subprocess.run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-ss', '%.1f' % at, '-i', str(video),
                        '-frames:v', '1', '-vf', "scale='min(960,iw)':-2", '-q:v', '3', str(dest)], capture_output=True)
    return r.returncode == 0 and dest.exists()


def enhanced_names(folder):
    """Names of the videos in folder that --enhance has already done."""
    f = folder / ENHANCED_LIST
    try:
        return set(json.loads(f.read_text()))
    except Exception:
        return set()


def remember_enhanced(dest):
    names = enhanced_names(dest.parent)
    names.add(dest.name)
    (dest.parent / ENHANCED_LIST).write_text(json.dumps(sorted(names), indent=1))


def find_jobs(root, enhance=False):
    """Files and DVD title sets under root that need an .mp4 (or, with enhance, a cleaned-up one)."""
    jobs = []
    dvd = {}
    sources = set()  # .mp4 files that were made from another original
    for path in sorted(root.rglob('*')):
        if not path.is_file() or hidden(path, root):
            continue
        ext = path.suffix.lower()
        m = VTS_RE.match(path.name)
        if m:
            if int(m.group(2)) > 0:
                dvd.setdefault((path.parent, m.group(1)), []).append(path)
            continue
        if ext in CONVERT_EXTS:
            dest = path.with_suffix('.mp4')
            have = any(path.with_suffix(e).exists() for e in PLAYABLE_EXTS)
            if have:
                sources.add(dest)
            if not have or (enhance and dest.exists() and dest.name not in enhanced_names(path.parent)):
                jobs.append({'src': [path], 'dest': dest, 'dvd': False, 'size': path.stat().st_size, 'replace': False})
    for (folder, n), parts in sorted(dvd.items()):
        parts.sort(key=lambda p: int(VTS_RE.match(p.name).group(2)))
        size = sum(p.stat().st_size for p in parts)
        dest = folder / ('VTS_%s.mp4' % n)
        sources.add(dest)
        if size >= MIN_DVD_SET_BYTES and (not dest.exists() or (enhance and dest.name not in enhanced_names(folder))):
            jobs.append({'src': parts, 'dest': dest, 'dvd': True, 'size': size, 'replace': False})
    if enhance:
        # Videos that were .mp4 (or .m4v, .mov) from the start: the original goes to .originals/.
        for path in sorted(root.rglob('*')):
            if (path.is_file() and not hidden(path, root) and path.suffix.lower() in PLAYABLE_EXTS
                    and path.with_suffix('.mp4') not in sources and path.name not in enhanced_names(path.parent)
                    and not (path.parent / ORIGINALS_DIR / path.name).exists()):
                jobs.append({'src': [path], 'dest': path.with_suffix('.mp4'), 'dvd': False, 'size': path.stat().st_size, 'replace': True})
    return jobs


def find_poster_jobs(root):
    """Each title folder (or loose video) in a section folder with no picture yet."""
    out = []
    for entry in sorted(root.iterdir()):
        if entry.name.startswith('.'):
            continue
        if entry.is_dir():
            files = [p for p in entry.rglob('*') if p.is_file() and not hidden(p, root)]
            if any(p.suffix.lower() in IMAGE_EXTS for p in files):
                continue
            videos = sorted((p for p in files if p.suffix.lower() in PLAYABLE_EXTS | CONVERT_EXTS), key=lambda p: str(p).lower())
            if videos:
                out.append((videos[0], entry / 'still.jpg'))
        elif entry.suffix.lower() in PLAYABLE_EXTS | CONVERT_EXTS:
            if not any(entry.with_suffix(e).exists() or entry.with_suffix('.still' + e).exists() for e in IMAGE_EXTS):
                out.append((entry, entry.with_suffix('.still.jpg')))
    return out


def gb(n):
    return '%.1f GB' % (n / 1e9) if n >= 1e8 else '%d MB' % max(1, n // 1_000_000)


def main():
    # Windows consoles can choke on accented file names; show a ? instead of stopping.
    for stream in (sys.stdout, sys.stderr):
        try:
            stream.reconfigure(errors='replace')
        except Exception:
            pass
    ap = argparse.ArgumentParser(description=__doc__.split('\n\n')[1], formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('folders', nargs='+', type=Path, help='section folders, such as ~/Dropbox/TV')
    ap.add_argument('--dry-run', action='store_true')
    ap.add_argument('--delete-originals', action='store_true')
    ap.add_argument('--no-posters', action='store_true')
    ap.add_argument('--quality', type=int, default=21)
    ap.add_argument('--only', default='')
    ap.add_argument('--enhance', action='store_true')
    ap.add_argument('--work-dir', type=Path, default=Path(tempfile.gettempdir()))
    args = ap.parse_args()

    if not args.dry_run:
        for tool in ('ffmpeg', 'ffprobe'):
            if shutil.which(tool) is None:
                sys.exit('%s was not found. Install ffmpeg first (https://ffmpeg.org; on a Mac: brew install ffmpeg; '
                         'on Windows: winget install Gyan.FFmpeg, then open a new terminal).' % tool)

    roots = []
    for f in args.folders:
        f = f.expanduser().resolve()
        if not f.is_dir():
            sys.exit('Not a folder: %s' % f)
        roots.append(f)

    only = args.only.lower()

    def wanted(root, path):
        # The title is the first folder (or the file) inside the section folder.
        return not only or only in path.relative_to(root).parts[0].lower()

    jobs = [(r, j) for r in roots for j in find_jobs(r, args.enhance) if wanted(r, j['src'][0])]
    total = sum(j['size'] for _, j in jobs)
    print('%d videos to %s (%s of originals).' % (len(jobs), 'convert or clean up' if args.enhance else 'convert', gb(total)))
    if args.dry_run:
        for root, j in jobs:
            src = j['src'][0]
            label = '%s (%d DVD files)' % (src.parent.relative_to(root), len(j['src'])) if j['dvd'] else str(src.relative_to(root))
            note = ' (original kept in %s/)' % ORIGINALS_DIR if j['replace'] else (' (redone from the original)' if args.enhance and j['dest'].exists() else '')
            print('  %s/%s -> %s%s' % (root.name, label, j['dest'].name, note))
        if not args.no_posters:
            posters = [p for r in roots for p in find_poster_jobs(r) if wanted(r, p[1])]
            print('%d posters to make.' % len(posters))
            for video, dest in posters:
                print('  %s' % dest)
        return

    done = failed = 0
    started = time.time()
    for i, (root, j) in enumerate(jobs, 1):
        src = j['src'][0]
        shown = src.parent.relative_to(root) if j['dvd'] else src.relative_to(root)
        print('\n[%d/%d] %s/%s (%s)' % (i, len(jobs), root.name, shown, gb(j['size'])))
        inp = 'concat:' + '|'.join(str(p) for p in j['src']) if j['dvd'] else str(src)
        tmp = args.work_dir / ('convert-%d-%s' % (os.getpid(), j['dest'].name))
        try:
            info = probe(inp)
            cmd, how = plan_command(inp, str(tmp), info, args.quality, j['dvd'], args.enhance)
            print('  %s...' % how)
            if subprocess.run(cmd).returncode != 0 or not tmp.exists():
                raise RuntimeError('ffmpeg failed')
            # Check nothing was lost. A DVD's length is the sum of its parts
            # (and only an estimate, so it gets more leeway).
            if j['dvd']:
                want = sum(duration_of(probe(str(p))) for p in j['src'])
                leeway = max(10.0, want * 0.05)
            else:
                want = duration_of(info)
                leeway = max(5.0, want * 0.02)
            got = duration_of(probe(str(tmp)))
            if want and got and abs(want - got) > leeway:
                raise RuntimeError('the new file is %.0f s long but the original is %.0f s; keeping the original' % (got, want))
            if not j['dvd'] and src.suffix.lower() == '.mkv':
                srt = j['dest'].with_suffix('.srt')
                if not srt.exists() and extract_subtitles(str(src), info, srt):
                    print('  saved subtitles to %s' % srt.name)
            if j['replace']:
                # The .mp4 being cleaned up is itself the original: keep it in .originals/
                # (unless --delete-originals), then put the new one in its place.
                if args.delete_originals:
                    src.unlink()
                else:
                    keep = src.parent / ORIGINALS_DIR
                    keep.mkdir(exist_ok=True)
                    shutil.move(str(src), str(keep / src.name))
                    print('  original moved to %s/%s' % (ORIGINALS_DIR, src.name))
            shutil.move(str(tmp), str(j['dest']))
            if args.enhance:
                remember_enhanced(j['dest'])
            print('  done: %s (%s)' % (j['dest'].name, gb(j['dest'].stat().st_size)))
            done += 1
            if args.delete_originals and not j['replace']:
                for p in j['src']:
                    p.unlink()
                print('  deleted the original')
        except KeyboardInterrupt:
            tmp.unlink(missing_ok=True)
            print('\nStopped. Run the script again to carry on.')
            sys.exit(1)
        except Exception as e:  # keep going with the next file
            tmp.unlink(missing_ok=True)
            failed += 1
            print('  FAILED: %s' % e)

    if not args.no_posters:
        made = 0
        for root in roots:
            for video, dest in find_poster_jobs(root):
                if not wanted(root, dest):
                    continue
                try:
                    secs = duration_of(probe(str(video)))
                except Exception:
                    secs = 0
                if make_poster(video, dest, secs):
                    made += 1
        print('\n%d posters made.' % made)

    mins = (time.time() - started) / 60
    print('\nConverted %d, failed %d, in %.0f minutes.' % (done, failed, mins))
    if failed:
        print('Failed files are untouched; they stay listed as "not converted yet" on the site.')


if __name__ == '__main__':
    main()
