sub init()
    m.top.functionName = "doRequest"
end sub

sub doRequest()
    req = m.top.request
    port = CreateObject("roMessagePort")
    xfer = CreateObject("roUrlTransfer")
    xfer.SetCertificatesFile("common:/certs/ca-bundle.crt")
    xfer.InitClientCertificates()
    xfer.RetainBodyOnError(true)
    xfer.SetMessagePort(port)
    xfer.SetUrl(req.url)
    if req.key <> invalid and req.key <> "" then xfer.AddHeader("X-Video-Key", req.key)

    if req.method = "POST"
        body = ""
        if req.form <> invalid
            for each name in req.form
                if body <> "" then body = body + "&"
                body = body + xfer.Escape(name) + "=" + xfer.Escape(req.form[name])
            end for
        end if
        xfer.AddHeader("Content-Type", "application/x-www-form-urlencoded")
        ok = xfer.AsyncPostFromString(body)
    else
        ok = xfer.AsyncGetToString()
    end if
    if not ok
        m.top.response = { code: 0, data: invalid, error: "The request couldn't be sent." }
        return
    end if

    msg = wait(30000, port)
    if type(msg) <> "roUrlEvent"
        xfer.AsyncCancel()
        m.top.response = { code: 0, data: invalid, error: "The site didn't answer." }
        return
    end if
    code = msg.GetResponseCode()
    data = ParseJson(msg.GetString())
    err = ""
    if code <> 200
        if data <> invalid and data.error <> invalid
            err = data.error
        else if code < 0
            err = "Couldn't reach the site (" + msg.GetFailureReason() + ")."
        else
            err = "The site answered with error " + code.ToStr() + "."
        end if
    end if
    m.top.response = { code: code, data: data, error: err }
end sub
