#!/bin/sh
set -eu

read_secret() {
  tr -d '\n\r' < "$1"
}

admin=$(read_secret /run/secrets/redis_admin_password)
tenant=$(read_secret /run/secrets/redis_tenant_password)
login=$(read_secret /run/secrets/redis_login_password)
platform=$(read_secret /run/secrets/redis_platform_password)

commands="+ping +auth +hello +client|setinfo +client|setname +select +get +set +setex +del +exists +incrby +expire +eval +evalsha +script|exists"
umask 077
acl=$(mktemp /tmp/users.acl.XXXXXX)
cat > "$acl" <<EOF
user default on sanitize-payload >${admin} ~* &* +@all
user tenant on resetkeys resetchannels >${tenant} ~pos:tenant:session:* ~pos:tenant:cache:* ~pos:login:nonce:* -@all ${commands}
user login on resetkeys resetchannels >${login} ~pos:login:nonce:* ~pos:login:rate:* -@all ${commands}
user platform on resetkeys resetchannels >${platform} ~pos:platform:session:* ~pos:platform:cache:* ~pos:login:nonce:* -@all ${commands}
EOF
unset admin tenant login platform

chmod 600 "$acl"
chown redis:redis "$acl"
mv -f "$acl" /tmp/users.acl

# Files written by earlier root-run containers must remain usable after the switch.
find /data -type f -user root \( -name '*.rdb' -o -name '*.aof' -o -name '*.manifest' \) -exec chown redis:redis {} +
if [ -d /data/appendonlydir ]; then
  chown redis:redis /data/appendonlydir
fi
exec /bin/setpriv --reuid redis --regid redis --clear-groups --no-new-privs \
  redis-server /usr/local/etc/redis/redis.conf --aclfile /tmp/users.acl
