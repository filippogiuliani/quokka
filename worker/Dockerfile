# Worker: puts a category on the new emails of the mailboxes (see worker.py)
FROM python:3.12-alpine
RUN adduser -D -u 1000 worker && mkdir -p /data && chown worker /data
RUN apk upgrade --no-cache && pip install --no-cache-dir --upgrade pip && pip install --no-cache-dir cryptography==50.0.2 pywebpush==2.5.0
WORKDIR /app
COPY classify.py inbox.py later.py push.py rules.py secret.py tang.py worker.py tasks.py merge.py ./
USER worker
ENV PYTHONUNBUFFERED=1 DATA=/data ACCOUNTS=/config/accounts.json
VOLUME /data
# notifications: the service Quokka talks to on the internal network (push.py)
EXPOSE 8025
# `docker run … <image> encrypt` makes an accounts.json entry with an encrypted password
# healthy while the rounds go on: the last one ended less than 10 minutes ago (worker.alive)
HEALTHCHECK --interval=60s --timeout=10s --start-period=10m --retries=2 \
  CMD python -c "import os,sys,time; sys.exit(time.time() - os.path.getmtime(os.environ['DATA'] + '/alive') > 600)"
ENTRYPOINT ["python", "worker.py"]
