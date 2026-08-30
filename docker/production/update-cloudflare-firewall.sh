#!/bin/sh
set -eu

[ "$(id -u)" -eq 0 ] || {
    echo "Run as root." >&2
    exit 77
}

ipv4="$(mktemp)"
ipv6="$(mktemp)"
trap 'rm -f "$ipv4" "$ipv6"' EXIT HUP INT TERM

curl --fail --silent --show-error https://www.cloudflare.com/ips-v4 >"$ipv4"
curl --fail --silent --show-error https://www.cloudflare.com/ips-v6 >"$ipv6"
[ -s "$ipv4" ] && [ -s "$ipv6" ] || {
    echo "Cloudflare address inventory is empty; firewall unchanged." >&2
    exit 69
}

grep -Eqv '^[0-9./]+$' "$ipv4" && {
    echo "Invalid Cloudflare IPv4 inventory; firewall unchanged." >&2
    exit 69
}
grep -Eqv '^[0-9a-fA-F:/]+$' "$ipv6" && {
    echo "Invalid Cloudflare IPv6 inventory; firewall unchanged." >&2
    exit 69
}

iptables -N SAAS-CLOUDFLARE 2>/dev/null || true
iptables -F SAAS-CLOUDFLARE
while IFS= read -r network; do
    iptables -A SAAS-CLOUDFLARE -s "$network" -p tcp \
        -m conntrack --ctorigdstport 443 -j ACCEPT
done <"$ipv4"
iptables -A SAAS-CLOUDFLARE -p tcp -m conntrack --ctorigdstport 443 -j DROP
iptables -A SAAS-CLOUDFLARE -j RETURN
iptables -C DOCKER-USER -j SAAS-CLOUDFLARE 2>/dev/null \
    || iptables -I DOCKER-USER 1 -j SAAS-CLOUDFLARE

ip6tables -N SAAS-CLOUDFLARE 2>/dev/null || true
ip6tables -F SAAS-CLOUDFLARE
while IFS= read -r network; do
    ip6tables -A SAAS-CLOUDFLARE -s "$network" -p tcp \
        -m conntrack --ctorigdstport 443 -j ACCEPT
done <"$ipv6"
ip6tables -A SAAS-CLOUDFLARE -p tcp -m conntrack --ctorigdstport 443 -j DROP
ip6tables -A SAAS-CLOUDFLARE -j RETURN
ip6tables -C DOCKER-USER -j SAAS-CLOUDFLARE 2>/dev/null \
    || ip6tables -I DOCKER-USER 1 -j SAAS-CLOUDFLARE

echo "Cloudflare-only Docker origin firewall updated."
