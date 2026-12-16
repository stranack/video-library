sub init()
    m.top.functionName = "storeLoop"
    m.port = CreateObject("roMessagePort")
    m.top.observeField("save", m.port)
    m.top.control = "RUN"
end sub

sub storeLoop()
    reg = CreateObject("roRegistrySection", "VideoLibrary")
    while true
        msg = wait(0, m.port)
        if type(msg) = "roSGNodeEvent" and msg.getField() = "save"
            item = msg.getData()
            if item <> invalid and item.name <> invalid
                if item.value = invalid or item.value = ""
                    reg.Delete(item.name)
                else
                    reg.Write(item.name, item.value)
                end if
                reg.Flush()
            end if
        end if
    end while
end sub
