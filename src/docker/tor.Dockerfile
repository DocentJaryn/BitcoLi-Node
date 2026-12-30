FROM alpine:3.25

RUN apk add --no-cache tor

USER 1000:1000
ENTRYPOINT ["tor", "-f", "/etc/tor/torrc"]
