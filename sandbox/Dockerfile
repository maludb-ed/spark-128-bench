# Agent sandbox for maludb-os application tasks: PHP 8.3, PostgreSQL 17, Python 3.12, Node, git.
# The agent runs as root INSIDE this container only; the repo proofs' `sudo -n -u postgres psql` works as written.
FROM ubuntu:24.04
ENV DEBIAN_FRONTEND=noninteractive LANG=C.UTF-8
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates curl gnupg sudo git openssl jq ripgrep less procps xz-utils libatomic1 \
      php8.3-cli php8.3-pgsql php8.3-mbstring php8.3-curl php8.3-xml php8.3-intl python3 python3-venv python3-pip \
 && install -d /usr/share/postgresql-common/pgdg \
 && curl -fsSL https://www.postgresql.org/media/keys/ACCC4CF8.asc -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc \
 && echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt noble-pgdg main" > /etc/apt/sources.list.d/pgdg.list \
 && apt-get update && apt-get install -y --no-install-recommends postgresql-17 postgresql-contrib-17 \
 && rm -rf /var/lib/apt/lists/*
COPY node /opt/node
ENV PATH=/opt/node/bin:/opt/harness/node_modules/.bin:$PATH
COPY harness /opt/harness
COPY entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh && git config --system --add safe.directory '*'
WORKDIR /work
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
