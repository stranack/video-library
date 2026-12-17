sub init()
    m.poster = m.top.findNode("poster")
    m.blank = m.top.findNode("blank")
    m.blankText = m.top.findNode("blankText")
    m.title = m.top.findNode("title")
    m.bar = m.top.findNode("bar")
end sub

sub showContent()
    c = m.top.itemContent
    if c = invalid then return
    m.title.text = c.title
    m.blankText.text = c.title
    m.poster.uri = c.HDPosterUrl
    tones = ["0x2f5e4fff", "0x7b3030ff", "0x2d4a6eff", "0x866628ff", "0x4d3d5eff", "0x3f4b40ff"]
    m.blank.color = tones[Len(c.title) mod 6]
    ' Continue watching: how far through, as a bar under the poster.
    if c.percent <> invalid and c.percent > 0
        m.bar.width = 160 * c.percent / 100
    else
        m.bar.width = 0
    end if
end sub

sub showFocus()
    m.title.color = "0xffffffff"
    if m.top.focusPercent < 0.5 then m.title.color = "0x9ba7a4ff"
end sub
