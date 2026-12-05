# SnappyMail as it is upstream, with the plugins proposed upstream added (login-oidc, auto-categories, send-later,
# snooze with its Italian translation): to try them outside Quokka.
# Built from the repository's root: docker build -f deploy/snappymail-oidc/Dockerfile -t snappymail-oidc .
# The base image is pinned: the plugins are tested against this version.
FROM djmaze/snappymail:v3.2.1
COPY plugins/login-oidc /plugins/login-oidc
COPY plugins/auto-categories /plugins/auto-categories
COPY plugins/send-later /plugins/send-later
COPY plugins/snooze /plugins/snooze
COPY deploy/snappymail-oidc/start.sh /start.sh
RUN chmod 755 /start.sh && rm -rf /plugins/auto-categories/tests && chown -R root:root /plugins
ENTRYPOINT ["/start.sh"]
