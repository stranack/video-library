' Video Library channel. The site does the work: this signs in with the
' family password, lists what api.php returns, and plays the stream address
' it hands out (straight from Dropbox).

sub init()
    m.rows = m.top.findNode("rows")
    m.status = m.top.findNode("status")
    m.heading = m.top.findNode("heading")
    m.episodes = m.top.findNode("episodes")
    m.epList = m.top.findNode("epList")
    m.epPoster = m.top.findNode("epPoster")
    m.epTitle = m.top.findNode("epTitle")
    m.epInfo = m.top.findNode("epInfo")
    m.video = m.top.findNode("video")

    m.store = CreateObject("roSGNode", "StoreTask")
    m.positions = ParseJson(m.global.positions)
    if m.positions = invalid then m.positions = {}
    m.lastSave = 0
    m.clock = CreateObject("roTimespan")
    m.mode = "loading"
    m.current = invalid
    m.retried = false

    m.rows.observeField("rowItemSelected", "onRowSelected")
    m.epList.observeField("itemSelected", "onEpisodeSelected")
    m.epList.observeField("itemFocused", "onEpisodeFocused")
    m.video.observeField("state", "onVideoState")
    m.video.notificationInterval = 5
    m.video.observeField("position", "onVideoPosition")

    if m.global.key = ""
        askServer()
    else
        loadCatalogue()
    end if
end sub

' ---- Talking to the site ---------------------------------------------------

sub callApi(action as String, extra as String, handler as String, form = invalid as Dynamic)
    task = CreateObject("roSGNode", "ApiTask")
    req = { url: m.global.server + "/api.php?action=" + action + extra, method: "GET", key: m.global.key }
    if form <> invalid
        req.method = "POST"
        req.form = form
    end if
    task.request = req
    task.observeField("response", handler)
    task.control = "RUN"
    m.task = task ' keep it alive until it answers
end sub

sub saveSetting(name as String, value as String)
    m.store.save = { name: name, value: value }
end sub

' ---- Signing in ----------------------------------------------------------------

sub askServer()
    showStatus("")
    d = CreateObject("roSGNode", "StandardKeyboardDialog")
    d.title = "Video Library address"
    d.message = ["The address of the video site, as on its admin page."]
    d.text = m.global.server
    d.buttons = ["Next"]
    d.observeField("buttonSelected", "onServerEntered")
    m.top.dialog = d
end sub

sub onServerEntered()
    d = m.top.dialog
    server = dialogText(d)
    if Right(server, 1) = "/" then server = Left(server, Len(server) - 1)
    if Left(server, 4) <> "http" then server = "https://" + server
    m.global.server = server
    d.close = true
    askPassword("")
end sub

sub askPassword(problem as String)
    d = CreateObject("roSGNode", "StandardKeyboardDialog")
    d.title = "Family password"
    msg = ["The password you use on the video site."]
    if problem <> "" then msg = [problem]
    d.message = msg
    d.keyboardDomain = "password"
    d.buttons = ["Sign in", "Change address"]
    d.observeField("buttonSelected", "onPasswordEntered")
    m.top.dialog = d
end sub

sub onPasswordEntered()
    d = m.top.dialog
    if d.buttonSelected = 1
        d.close = true
        askServer()
        return
    end if
    password = dialogText(d)
    d.close = true
    showStatus("Signing in...")
    callApi("login", "", "onLogin", { password: password })
end sub

sub onLogin(event as Object)
    r = event.getData()
    if r.code = 200 and r.data <> invalid and r.data.key <> invalid
        m.global.key = r.data.key
        saveSetting("server", m.global.server)
        saveSetting("key", r.data.key)
        loadCatalogue()
    else
        askPassword(r.error)
    end if
end sub

function dialogText(d as Object) as String
    if d.textEditBox <> invalid then return d.textEditBox.text
    return d.text
end function

sub signOut()
    m.global.key = ""
    saveSetting("key", "")
    m.rows.visible = false
    askServer()
end sub

' ---- The shelves ---------------------------------------------------------------

sub loadCatalogue()
    showStatus("Loading the library...")
    callApi("catalogue", "", "onCatalogue")
end sub

sub onCatalogue(event as Object)
    r = event.getData()
    if r.code = 403
        m.global.key = ""
        saveSetting("key", "")
        askPassword("Please sign in again.")
        return
    end if
    if r.code <> 200 or r.data = invalid
        showStatus(r.error + chr(10) + "Press OK to try again.")
        m.mode = "failed"
        return
    end if
    m.catalogue = r.data
    if r.data.site <> invalid then m.heading.text = r.data.site
    ' Look-ups for titles and videos by id
    m.titles = {}
    m.videos = {}
    for each sec in r.data.sections
        for each t in sec.titles
            m.titles[t.id] = t
            for i = 0 to t.videos.Count() - 1
                m.videos[t.videos[i].id] = { title: t, index: i }
            end for
        end for
    end for
    buildRows()
    showHome()
end sub

sub buildRows()
    root = CreateObject("roSGNode", "ContentNode")

    ' Continue watching: the latest unfinished video of each title.
    keep = []
    for each vid in m.positions
        p = m.positions[vid]
        if m.videos[vid] <> invalid and p.done <> true and p.t > 30 then keep.Push({ vid: vid, at: p.at })
    end for
    keep.SortBy("at", "r")
    seen = {}
    row = CreateObject("roSGNode", "ContentNode")
    row.title = "Continue watching"
    for each k in keep
        info = m.videos[k.vid]
        if seen[info.title.id] = invalid and row.getChildCount() < 15
            seen[info.title.id] = true
            p = m.positions[k.vid]
            item = makeItem(info.title, k.vid)
            if p.d <> invalid and p.d > 0 then item.percent = Int(100 * p.t / p.d)
            if info.title.videos.Count() > 1 then item.title = info.title.videos[info.index].name
            row.appendChild(item)
        end if
    end for
    if row.getChildCount() > 0 then root.appendChild(row)

    for each sec in m.catalogue.sections
        if sec.titles.Count() > 0
            row = CreateObject("roSGNode", "ContentNode")
            row.title = sec.label
            for each t in sec.titles
                row.appendChild(makeItem(t, ""))
            end for
            root.appendChild(row)
        end if
    end for
    m.rows.content = root
end sub

function makeItem(t as Object, vid as String) as Object
    item = CreateObject("roSGNode", "ContentNode")
    item.addFields({ tid: t.id, vid: vid, percent: 0 })
    item.title = t.name
    if t.poster <> invalid then item.HDPosterUrl = t.poster
    return item
end function

sub showHome()
    m.mode = "home"
    showStatus("")
    m.episodes.visible = false
    m.video.visible = false
    if m.rows.content = invalid or m.rows.content.getChildCount() = 0
        showStatus("Nothing to watch yet. Videos appear here once they've been converted to .mp4 on the site.")
        return
    end if
    m.rows.visible = true
    m.rows.setFocus(true)
end sub

sub onRowSelected()
    sel = m.rows.rowItemSelected
    item = m.rows.content.getChild(sel[0]).getChild(sel[1])
    if item.vid <> ""
        playVideo(item.vid)
    else
        openTitle(item.tid)
    end if
end sub

' ---- A show's episodes -------------------------------------------------------------

sub openTitle(tid as String)
    t = m.titles[tid]
    if t = invalid then return
    if t.videos.Count() = 1
        playVideo(t.videos[0].id)
        return
    end if
    m.openTitleId = tid
    m.epTitle.text = t.name
    m.epInfo.text = titleBlurb(t)
    m.epPoster.uri = ""
    if t.poster <> invalid then m.epPoster.uri = t.poster
    fillEpisodes()
    m.rows.visible = false
    m.episodes.visible = true
    m.mode = "episodes"
    ' Start on the first episode not yet finished.
    first = 0
    for i = 0 to t.videos.Count() - 1
        p = m.positions[t.videos[i].id]
        if p = invalid or p.done <> true
            first = i
            exit for
        end if
    end for
    m.epList.jumpToItem = first
    m.epList.setFocus(true)
end sub

sub fillEpisodes()
    t = m.titles[m.openTitleId]
    content = CreateObject("roSGNode", "ContentNode")
    for each v in t.videos
        line = ""
        if v.group <> "" then line = v.group + " - "
        if v.episode <> invalid then line = line + v.episode.ToStr() + ". "
        line = line + v.name
        p = m.positions[v.id]
        if p <> invalid
            if p.done = true
                line = line + "   (watched)"
            else if p.t > 30
                line = line + "   (stopped at " + clock(p.t) + ")"
            end if
        end if
        item = content.createChild("ContentNode")
        item.title = line
    end for
    m.epList.content = content
end sub

' Under the list: the focused episode's summary, or the show's description and genres.
sub onEpisodeFocused()
    t = m.titles[m.openTitleId]
    if t = invalid then return
    i = m.epList.itemFocused
    text = ""
    if i >= 0 and i < t.videos.Count()
        d = t.videos[i].description
        if d <> invalid then text = d
    end if
    if text = "" then text = titleBlurb(t)
    m.epInfo.text = text
end sub

function titleBlurb(t as Object) as String
    text = ""
    if t.genres <> invalid and t.genres.Count() > 0
        for each g in t.genres
            if text <> "" then text = text + ", "
            text = text + g
        end for
        text = text + ". "
    end if
    text = text + joinNames("Directed by ", t.directors) + joinNames("Created by ", t.creators) + joinNames("Starring ", t.cast)
    if t.description <> invalid then text = text + t.description
    return text
end function

' "Starring A, B, C. " or "" when there's nobody.
function joinNames(label as String, names as Dynamic) as String
    if names = invalid or names.Count() = 0 then return ""
    s = ""
    for each n in names
        if s <> "" then s = s + ", "
        s = s + n
    end for
    return label + s + ". "
end function

sub onEpisodeSelected()
    t = m.titles[m.openTitleId]
    playVideo(t.videos[m.epList.itemSelected].id)
end sub

' ---- Playing ---------------------------------------------------------------------------

sub playVideo(vid as String)
    m.current = vid
    m.retried = false
    m.returnTo = m.mode
    showStatus("Starting...")
    m.rows.visible = false
    m.episodes.visible = false
    callApi("stream", "&v=" + vid, "onStreamUrl")
end sub

sub onStreamUrl(event as Object)
    r = event.getData()
    if r.code <> 200 or r.data = invalid or r.data.url = invalid
        showStatus(r.error)
        backFromVideo()
        return
    end if
    info = m.videos[m.current]
    v = info.title.videos[info.index]
    content = CreateObject("roSGNode", "ContentNode")
    content.url = r.data.url
    content.streamFormat = "mp4"
    content.title = v.name
    if v.subtitles.Count() > 0 then content.subtitleConfig = { TrackName: v.subtitles[0] }
    p = m.positions[m.current]
    if m.resumeAt <> invalid
        content.PlayStart = m.resumeAt
        m.resumeAt = invalid
    else if p <> invalid and p.done <> true and p.t > 30
        content.PlayStart = p.t
    end if
    showStatus("")
    m.video.content = content
    m.video.visible = true
    m.video.setFocus(true)
    m.video.control = "play"
    m.mode = "video"
end sub

sub onVideoPosition()
    if m.current = invalid or m.mode <> "video" then return
    rememberPosition(false)
end sub

sub rememberPosition(finished as Boolean)
    t = m.video.position
    d = m.video.duration
    if d = invalid or d <= 0 then return
    done = finished or t >= d * 0.97 or (d >= 1200 and d - t < 90)
    entry = { t: Int(t), d: Int(d), at: CreateObject("roDateTime").AsSeconds(), done: done }
    if done then entry.t = 0
    m.positions[m.current] = entry
    ' Write to the registry now and then, not every few seconds.
    if done or m.clock.TotalSeconds() - m.lastSave > 20
        m.lastSave = m.clock.TotalSeconds()
        trimPositions()
        saveSetting("positions", FormatJson(m.positions))
    end if
end sub

sub trimPositions()
    if m.positions.Count() <= 300 then return
    list = []
    for each vid in m.positions
        list.Push({ vid: vid, at: m.positions[vid].at })
    end for
    list.SortBy("at")
    for i = 0 to list.Count() - 301
        m.positions.Delete(list[i].vid)
    end for
end sub

sub onVideoState()
    state = m.video.state
    if state = "finished"
        rememberPosition(true)
        info = m.videos[m.current]
        nextIndex = info.index + 1
        if nextIndex < info.title.videos.Count()
            m.mode = m.returnTo
            playVideoKeepingReturn(info.title.videos[nextIndex].id)
        else
            backFromVideo()
        end if
    else if state = "error"
        ' Dropbox links last four hours; after a long pause, get a new one once.
        if not m.retried
            m.retried = true
            m.resumeAt = Int(m.video.position)
            callApi("stream", "&v=" + m.current + "&fresh=1", "onStreamUrl")
        else
            showStatus("This video couldn't be played. " + m.video.errorMsg)
            backFromVideo()
        end if
    end if
end sub

sub playVideoKeepingReturn(vid as String)
    back = m.returnTo
    playVideo(vid)
    m.returnTo = back
end sub

sub backFromVideo()
    if m.mode = "video" then rememberPosition(false)
    saveSetting("positions", FormatJson(m.positions))
    m.video.control = "stop"
    m.video.visible = false
    m.current = invalid
    buildRows()
    if m.returnTo = "episodes"
        m.mode = "episodes"
        fillEpisodes()
        m.episodes.visible = true
        m.epList.setFocus(true)
    else
        showHome()
    end if
end sub

' ---- Remote ---------------------------------------------------------------------------

function onKeyEvent(key as String, press as Boolean) as Boolean
    if not press then return false
    if key = "back"
        if m.mode = "video"
            backFromVideo()
            return true
        else if m.mode = "episodes"
            showHome()
            return true
        end if
    else if key = "OK" and m.mode = "failed"
        loadCatalogue()
        return true
    else if key = "options" and (m.mode = "home" or m.mode = "episodes" or m.mode = "failed")
        d = CreateObject("roSGNode", "StandardMessageDialog")
        d.title = "Video Library"
        d.message = ["Signed in to " + m.global.server]
        d.buttons = ["Reload the library", "Sign out", "Cancel"]
        d.observeField("buttonSelected", "onOptions")
        m.top.dialog = d
        return true
    end if
    return false
end function

sub onOptions()
    d = m.top.dialog
    choice = d.buttonSelected
    d.close = true
    if choice = 0
        m.rows.visible = false
        m.episodes.visible = false
        loadCatalogue()
    else if choice = 1
        signOut()
    end if
end sub

' ---- Helpers ---------------------------------------------------------------------------

sub showStatus(text as String)
    m.status.text = text
    m.status.visible = text <> ""
end sub

function clock(seconds as Integer) as String
    h = Int(seconds / 3600)
    mins = Int((seconds mod 3600) / 60)
    s = seconds mod 60
    out = ""
    if h > 0
        out = h.ToStr() + ":"
        if mins < 10 then out = out + "0"
    end if
    out = out + mins.ToStr() + ":"
    if s < 10 then out = out + "0"
    return out + s.ToStr()
end function
