FROM alpine:3.20
RUN apk add --no-cache fetchmail ca-certificates && adduser -D -h /home/fetch fetch
USER fetch
COPY --chown=fetch entrypoint.sh /home/fetch/entrypoint.sh
CMD ["sh", "/home/fetch/entrypoint.sh"]
