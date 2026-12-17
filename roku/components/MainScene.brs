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
    m.grid = m.top.findNode("grid")
    m.gridInfo = m.top.findNode("gridInfo")

    m.store = CreateObject("roSGNode", "StoreTask")
    m.positions = ParseJson(m.global.positions)
    if m.positions = invalid then m.positions = {}
    m.lastSave = 0
    m.clock = CreateObject("roTimespan")
    m.mode = "loading"
    m.stack = []
    m.owner = false
    m.openTitleId = ""
    m.current = invalid
    m.retried = false

    m.rows.observeField("rowItemSelected", "onRowSelected")
    m.epList.observeField("itemSelected", "onEpisodeSelected")
    m.grid.observeField("itemSelected", "onGridSelected")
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
    d.title = "Password"
    msg = ["The family password, or the admin password to also mark titles watched and remove them."]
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
    m.owner = (r.data.owner = true)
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
    openStartPage()
end sub

' The channel opens on Movies as a full page of posters (Back from there shows the shelves).
' While Movies is still empty, the first section that has something is used instead.
sub openStartPage()
    pick = ""
    for each sec in m.catalogue.sections
        if sec.titles.Count() > 0
            if pick = "" or LCase(sec.key) = "movies" then pick = sec.key
        end if
    end for
    m.stack = []
    if pick = ""
        showHome()
        return
    end if
    m.rows.visible = false
    openGrid(pick, "")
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
            ' First card: the whole section as a full page of posters.
            all = CreateObject("roSGNode", "ContentNode")
            all.addFields({ tid: "", vid: "", secKey: sec.key, percent: 0 })
            all.title = "See all " + sec.titles.Count().ToStr() + " " + sec.label
            row.appendChild(all)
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
    ' A full bar under the poster means the admin has marked it watched.
    pct = 0
    if t.watched = true then pct = 100
    item.addFields({ tid: t.id, vid: vid, secKey: "", percent: pct })
    item.title = t.name
    if t.poster <> invalid then item.HDPosterUrl = t.poster
    return item
end function

sub showHome()
    m.stack = []
    m.mode = "home"
    showStatus("")
    m.episodes.visible = false
    m.grid.visible = false
    m.gridInfo.text = ""
    m.video.visible = false
    if m.catalogue <> invalid and m.catalogue.site <> invalid then m.heading.text = m.catalogue.site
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
    if item.secKey <> ""
        openGrid(item.secKey, "")
    else if item.vid <> ""
        playVideo(item.vid)
    else
        openTitle(item.tid)
    end if
end sub

' ---- Screens: a title's page, and lists (a person, a genre, search results) ------
' m.stack holds where Back goes: {kind: "title", tid} or {kind: "list", heading, items}.

sub openTitle(tid as String)
    if m.titles[tid] = invalid then return
    m.stack.Push({ kind: "title", tid: tid })
    showTop()
end sub

sub openList(heading as String, items as Object)
    if items.Count() = 0
        showMessage(heading, "Nothing found.")
        return
    end if
    m.stack.Push({ kind: "list", heading: heading, items: items })
    showTop()
end sub

' Show whatever is on top of the stack, or the shelves when it's empty.
sub showTop()
    if m.stack.Count() = 0
        showHome()
        return
    end if
    s = m.stack.Peek()
    m.rows.visible = false
    if s.kind = "grid"
        showGrid(s)
        return
    end if
    m.grid.visible = false
    m.gridInfo.text = ""
    if m.catalogue <> invalid and m.catalogue.site <> invalid then m.heading.text = m.catalogue.site
    showStatus("")
    m.episodes.visible = true
    m.mode = "episodes"
    if s.kind = "title"
        t = m.titles[s.tid]
        if t = invalid
            m.stack.Pop()
            showTop()
            return
        end if
        m.openTitleId = s.tid
        heading = t.name
        if t.years <> invalid and t.years <> "" then heading = heading + "  (" + t.years + ")"
        if t.watched = true then heading = heading + "  - watched"
        m.epTitle.text = heading
        m.epInfo.text = titleBlurb(t)
        m.epPoster.uri = ""
        if t.poster <> invalid then m.epPoster.uri = t.poster
        m.epPoster.visible = true
        fillEpisodes()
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
    else
        m.openTitleId = ""
        m.epTitle.text = s.heading
        m.epInfo.text = ""
        m.epPoster.visible = false
        content = CreateObject("roSGNode", "ContentNode")
        m.epItems = s.items
        for each it in s.items
            item = content.createChild("ContentNode")
            item.title = it.label
        end for
        m.epList.content = content
        m.epList.jumpToItem = 0
    end if
    m.epList.setFocus(true)
end sub

' A title's list: its videos, then (admin) watched and remove, then its people.
sub fillEpisodes()
    t = m.titles[m.openTitleId]
    content = CreateObject("roSGNode", "ContentNode")
    m.epItems = []
    for each v in t.videos
        line = ""
        if t.videos.Count() = 1
            line = "Play"
        else
            if v.group <> "" then line = v.group + " - "
            if v.episode <> invalid then line = line + v.episode.ToStr() + ". "
            line = line + v.name
        end if
        p = m.positions[v.id]
        if p <> invalid
            if p.done = true
                line = line + "   (watched)"
            else if p.t > 30
                line = line + "   (stopped at " + clock(p.t) + ")"
            end if
        end if
        m.epItems.Push({ kind: "video", vid: v.id, label: line, description: v.description })
    end for
    if m.owner
        if t.watched = true
            m.epItems.Push({ kind: "watched", value: false, label: "Mark as unwatched" })
        else
            m.epItems.Push({ kind: "watched", value: true, label: "Mark as watched" })
        end if
    end if
    seen = {}
    for each group in [t.directors, t.creators, t.cast]
        if group <> invalid
            for each name in group
                if seen[name] = invalid
                    seen[name] = true
                    m.epItems.Push({ kind: "person", name: name, label: "More with " + name })
                end if
            end for
        end if
    end for
    if m.owner then m.epItems.Push({ kind: "remove", label: "Remove from library" })
    for each it in m.epItems
        item = content.createChild("ContentNode")
        item.title = it.label
    end for
    m.epList.content = content
end sub

' Under the list: the focused episode's summary, or the show's description and credits.
sub onEpisodeFocused()
    if m.openTitleId = "" or m.epItems = invalid then return
    t = m.titles[m.openTitleId]
    if t = invalid then return
    i = m.epList.itemFocused
    text = ""
    if i >= 0 and i < m.epItems.Count()
        d = m.epItems[i].description
        if d <> invalid then text = d
    end if
    if text = "" then text = titleBlurb(t)
    m.epInfo.text = text
end sub

function titleBlurb(t as Object) as String
    text = ""
    ' Rotten Tomatoes critics score from OMDb; absent (invalid) for many TV shows and documentaries.
    if t.rt_score <> invalid and Type(t.rt_score) <> "String" and Type(t.rt_score) <> "roString"
        text = "Rotten Tomatoes " + Str(Int(t.rt_score)).Trim() + "%. "
    end if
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
    i = m.epList.itemSelected
    if m.epItems = invalid or i < 0 or i >= m.epItems.Count() then return
    it = m.epItems[i]
    if it.kind = "video"
        playVideo(it.vid)
    else if it.kind = "title"
        openTitle(it.tid)
    else if it.kind = "person"
        openList(it.name, titleItems(titlesWithPerson(it.name)))
    else if it.kind = "genre"
        openGrid(it.sec, it.name)
    else if it.kind = "gridgenre"
        m.stack.Pop()
        g = m.stack.Peek()
        if g <> invalid and g.kind = "grid"
            g.genre = it.name
            g.focus = 0
        end if
        showTop()
    else if it.kind = "watched"
        setWatched(m.openTitleId, it.value, "manual")
    else if it.kind = "remove"
        confirmRemove()
    end if
end sub

' ---- Full-page grids: a whole section, or a genre (the website's section page) --------
' Stack entry: {kind: "grid", sec: section key or "", genre: "" or a name, sort: "name"|"added", watch: ""|"no", focus}

sub openGrid(sec as String, genre as String)
    m.stack.Push({ kind: "grid", sec: sec, genre: genre, sort: "name", watch: "", focus: 0 })
    showTop()
end sub

function gridTitles(g as Object) as Object
    out = []
    for each sec in m.catalogue.sections
        if g.sec = "" or sec.key = g.sec
            for each t in sec.titles
                keep = true
                if g.watch = "no" and t.watched = true then keep = false
                if keep and g.genre <> "" then keep = hasGenre(t, g.genre)
                if keep then out.Push(t)
            end for
        end if
    end for
    if g.sort = "added" then out.SortBy("added", "r")
    return out
end function

function hasGenre(t as Object, genre as String) as Boolean
    if t.genres = invalid then return false
    for each x in t.genres
        if x = genre then return true
    end for
    return false
end function

function sectionLabel(key as String) as String
    for each sec in m.catalogue.sections
        if sec.key = key then return sec.label
    end for
    return ""
end function

sub showGrid(g as Object)
    m.episodes.visible = false
    m.mode = "grid"
    list = gridTitles(g)
    m.gridTids = []
    content = CreateObject("roSGNode", "ContentNode")
    for each t in list
        content.appendChild(makeItem(t, ""))
        m.gridTids.Push(t.id)
    end for
    heading = "All titles"
    if g.sec <> "" then heading = sectionLabel(g.sec)
    if g.genre <> ""
        if g.sec = "" then heading = g.genre else heading = heading + ": " + g.genre
    end if
    m.heading.text = heading
    info = list.Count().ToStr() + " titles"
    if list.Count() = 1 then info = "1 title"
    if g.sort = "added" then info = info + ", recently added first" else info = info + ", A to Z"
    if g.watch = "no" then info = info + ", not watched yet"
    m.gridInfo.text = info + ".   Press * for Movies, TV, Documentaries, sorting and filters."
    m.grid.content = content
    m.grid.visible = true
    if list.Count() = 0
        showStatus("Nothing here yet. Press * for other sections or filters.")
        m.grid.setFocus(false)
        m.top.setFocus(true)
        return
    end if
    showStatus("")
    f = g.focus
    if f >= list.Count() then f = list.Count() - 1
    m.grid.jumpToItem = f
    m.grid.setFocus(true)
end sub

sub onGridSelected()
    i = m.grid.itemSelected
    if m.gridTids = invalid or i < 0 or i >= m.gridTids.Count() then return
    m.stack.Peek().focus = i
    openTitle(m.gridTids[i])
end sub

sub changeGrid(choice as String)
    g = m.stack.Peek()
    if g = invalid or g.kind <> "grid" then return
    if choice = "grid-genre"
        ' Genres among this page's titles, picked from a list; the pick replaces this page's genre.
        counts = {}
        names = []
        for each t in gridTitles({ sec: g.sec, genre: "", sort: "name", watch: g.watch })
            if t.genres <> invalid
                for each x in t.genres
                    if counts[x] = invalid
                        counts[x] = 0
                        names.Push(x)
                    end if
                    counts[x] = counts[x] + 1
                end for
            end if
        end for
        if names.Count() = 0
            showMessage("Genres", "No genres yet for these titles.")
            return
        end if
        names.Sort("i")
        items = []
        for each x in names
            items.Push({ kind: "gridgenre", name: x, label: x + "  (" + counts[x].ToStr() + ")" })
        end for
        m.stack.Push({ kind: "list", heading: "Pick a genre", items: items })
        showTop()
        return
    end if
    if choice = "sort-name" then g.sort = "name"
    if choice = "sort-added" then g.sort = "added"
    if choice = "grid-allgenres" then g.genre = ""
    if choice = "grid-watch-no" then g.watch = "no"
    if choice = "grid-watch-all" then g.watch = ""
    g.focus = 0
    showTop()
end sub

' ---- Finding titles (the website's person, genre, search and watched pages) ----

function allTitles() as Object
    out = []
    for each sec in m.catalogue.sections
        for each t in sec.titles
            out.Push(t)
        end for
    end for
    return out
end function

function titleItems(list as Object) as Object
    items = []
    for each t in list
        label = t.name
        if t.year <> invalid then label = label + " (" + t.year.ToStr() + ")"
        if t.watched = true then label = label + "   (watched)"
        items.Push({ kind: "title", tid: t.id, label: label })
    end for
    return items
end function

function hasName(names as Dynamic, want as String) as Boolean
    if names = invalid then return false
    for each n in names
        if LCase(n) = want then return true
    end for
    return false
end function

function titlesWithPerson(name as String) as Object
    want = LCase(name)
    out = []
    for each t in allTitles()
        if hasName(t.directors, want) or hasName(t.creators, want) or hasName(t.cast, want) then out.Push(t)
    end for
    return out
end function

function titlesInGenre(genre as String) as Object
    out = []
    for each t in allTitles()
        if t.genres <> invalid
            for each g in t.genres
                if g = genre
                    out.Push(t)
                    exit for
                end if
            end for
        end if
    end for
    return out
end function

sub openGenres()
    counts = {}
    names = []
    for each t in allTitles()
        if t.genres <> invalid
            for each g in t.genres
                if counts[g] = invalid
                    counts[g] = 0
                    names.Push(g)
                end if
                counts[g] = counts[g] + 1
            end for
        end if
    end for
    names.Sort("i")
    items = []
    for each g in names
        items.Push({ kind: "genre", sec: "", name: g, label: g + "  (" + counts[g].ToStr() + ")" })
    end for
    openList("Genres", items)
end sub

sub openUnwatched()
    out = []
    for each t in allTitles()
        if t.watched <> true then out.Push(t)
    end for
    openList("Not watched yet", titleItems(out))
end sub

sub askSearch()
    d = CreateObject("roSGNode", "StandardKeyboardDialog")
    d.title = "Search"
    d.message = ["A title, or a director's or actor's name."]
    d.buttons = ["Search", "Cancel"]
    d.observeField("buttonSelected", "onSearchEntered")
    m.top.dialog = d
end sub

sub onSearchEntered()
    d = m.top.dialog
    q = LCase(dialogText(d).Trim())
    pressed = d.buttonSelected
    d.close = true
    if pressed <> 0 or q = "" then return
    out = []
    for each t in allTitles()
        hay = LCase(t.name) + " | " + LCase(joinNames("", t.directors) + joinNames("", t.creators) + joinNames("", t.cast))
        if Instr(1, hay, q) > 0 then out.Push(t)
    end for
    openList("Search: " + q, titleItems(out))
end sub

' ---- Admin: watched marks and removing a title -----------------------------------

sub setWatched(tid as String, value as Boolean, how as String)
    t = m.titles[tid]
    if t = invalid or not m.owner then return
    t.watched = value
    flag = "0"
    if value then flag = "1"
    callApi("watched", "", "onAdminDone", { t: tid, watched: flag, how: how })
    buildRows()
    if m.mode = "episodes" and m.openTitleId = tid
        idx = m.epList.itemFocused
        showTop()
        m.epList.jumpToItem = idx
    end if
end sub

sub onAdminDone(event as Object)
    r = event.getData()
    if r.code <> 200 then showMessage("Couldn't save", r.error)
end sub

sub confirmRemove()
    t = m.titles[m.openTitleId]
    d = CreateObject("roSGNode", "StandardMessageDialog")
    d.title = "Remove " + t.name + "?"
    d.message = ["It disappears from the library here and on the website. Nothing is deleted from Dropbox, and you can restore it on the website's admin page."]
    d.buttons = ["Remove", "Cancel"]
    d.observeField("buttonSelected", "onRemoveChosen")
    m.top.dialog = d
end sub

sub onRemoveChosen()
    d = m.top.dialog
    choice = d.buttonSelected
    d.close = true
    if choice <> 0 then return
    callApi("hide", "", "onRemoved", { t: m.openTitleId })
end sub

sub onRemoved(event as Object)
    r = event.getData()
    if r.code <> 200
        showMessage("Couldn't remove it", r.error)
        return
    end if
    m.stack = []
    m.episodes.visible = false
    loadCatalogue()
end sub

sub showMessage(title as String, text as String)
    d = CreateObject("roSGNode", "StandardMessageDialog")
    d.title = title
    d.message = [text]
    d.buttons = ["OK"]
    d.observeField("buttonSelected", "onMessageClosed")
    m.top.dialog = d
end sub

sub onMessageClosed()
    m.top.dialog.close = true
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
            ' The admin finishing a title's last video marks it watched, as on the website.
            if m.owner and info.title.watched <> true then setWatched(info.title.id, true, "end")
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
        idx = m.epList.itemFocused
        showTop()
        m.epList.jumpToItem = idx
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
        else if m.mode = "episodes" or m.mode = "grid"
            if m.stack.Count() > 0 then m.stack.Pop()
            showTop()
            return true
        end if
    else if key = "OK" and m.mode = "failed"
        loadCatalogue()
        return true
    else if key = "options" and (m.mode = "home" or m.mode = "episodes" or m.mode = "grid" or m.mode = "failed")
        m.optionKeys = []
        labels = []
        if m.mode = "grid"
            ' This page's own choices, as on the website's section page.
            g = m.stack.Peek()
            if g.sort = "added"
                m.optionKeys.Push("sort-name")
                labels.Push("Sort A to Z")
            else
                m.optionKeys.Push("sort-added")
                labels.Push("Sort by recently added")
            end if
            m.optionKeys.Push("grid-genre")
            labels.Push("Pick a genre")
            if g.genre <> ""
                m.optionKeys.Push("grid-allgenres")
                labels.Push("All genres")
            end if
            if m.owner
                if g.watch = "no"
                    m.optionKeys.Push("grid-watch-all")
                    labels.Push("Show watched titles too")
                else
                    m.optionKeys.Push("grid-watch-no")
                    labels.Push("Only titles not watched yet")
                end if
            end if
        end if
        if m.catalogue <> invalid
            ' The website's section tabs: each opens that section's full page of posters.
            for each sec in m.catalogue.sections
                m.optionKeys.Push("sec:" + sec.key)
                labels.Push("Browse " + sec.label)
            end for
            m.optionKeys.Push("home")
            labels.Push("Home shelves")
            m.optionKeys.Append(["search", "genres"])
            labels.Append(["Search", "Browse by genre"])
            if m.owner
                m.optionKeys.Push("unwatched")
                labels.Push("Not watched yet")
            end if
        end if
        m.optionKeys.Append(["reload", "signout", "cancel"])
        labels.Append(["Reload the library", "Sign out", "Cancel"])
        who = "family"
        if m.owner then who = "admin"
        d = CreateObject("roSGNode", "StandardMessageDialog")
        d.title = "Video Library"
        info = CreateObject("roAppInfo")
        d.message = ["Signed in to " + m.global.server + " (" + who + "). Channel version " + info.GetVersion()]
        d.buttons = labels
        d.observeField("buttonSelected", "onOptions")
        m.top.dialog = d
        return true
    end if
    return false
end function

sub onOptions()
    d = m.top.dialog
    choice = m.optionKeys[d.buttonSelected]
    d.close = true
    if choice = "home"
        showHome()
    else if Left(choice, 4) = "sec:"
        m.stack = []
        m.rows.visible = false
        openGrid(Mid(choice, 5), "")
    else if Left(choice, 5) = "sort-" or Left(choice, 5) = "grid-"
        changeGrid(choice)
    else if choice = "search"
        askSearch()
    else if choice = "genres"
        openGenres()
    else if choice = "unwatched"
        openUnwatched()
    else if choice = "reload"
        m.stack = []
        m.rows.visible = false
        m.episodes.visible = false
        loadCatalogue()
    else if choice = "signout"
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
