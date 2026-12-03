# SnappyMail as it is upstream, with the login-oidc plugin added: to try the plugin outside Quokka.
# Built from the repository's root: docker build -f deploy/snappymail-oidc/Dockerfile -t snappymail-oidc .
# The base image is pinned: the plugin is tested against this version.
FROM djmaze/snappymail:v3.2.1
COPY plugins/login-oidc /login-oidc
COPY deploy/snappymail-oidc/start.sh /start.sh
RUN chmod 755 /start.sh && chown -R root:root /login-oidc
ENTRYPOINT ["/start.sh"]
