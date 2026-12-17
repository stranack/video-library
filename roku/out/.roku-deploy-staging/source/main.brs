' Video Library channel: starts the scene and hands it what this Roku
' remembers (the site address, the sign-in key and where each video stopped).
sub Main(args as Dynamic)
    screen = CreateObject("roSGScreen")
    port = CreateObject("roMessagePort")
    screen.SetMessagePort(port)

    reg = CreateObject("roRegistrySection", "VideoLibrary")
    m.global = screen.getGlobalNode()
    m.global.addFields({
        server: readOr(reg, "server", "https://stranack.ca/videos"),
        key: readOr(reg, "key", ""),
        positions: readOr(reg, "positions", "{}")
    })

    scene = screen.CreateScene("MainScene")
    screen.show()

    while true
        msg = wait(0, port)
        if type(msg) = "roSGScreenEvent" and msg.isScreenClosed() then return
    end while
end sub

function readOr(reg as Object, name as String, fallback as String) as String
    if reg.Exists(name) then return reg.Read(name)
    return fallback
end function
