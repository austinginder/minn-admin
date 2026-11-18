#!/bin/bash
# Every PHP suite (wp eval-file), one at a time. Release pre-flight part 3
# runs this alongside run-all.sh, which runs the browser suites.
#
#   ./run-php.sh [output-dir]
#
# Single-site suites run on the site this checkout sits in, or MINN_PHP_SITE.
# The network suites need a multisite lab and SKIP without one:
#   MINN_PHP_NETWORK     the network's root path
#   MINN_PHP_SUBSITE     URL of a site on it other than the main one
#   MINN_PHP_NET2_URL    URL of a site on a second network (WP Multi Network)
#   MINN_PHP_NET2_USER   that network's super admin, who is not one on the first
# The WP Freighter sections need a site running WP Freighter, and SKIP without:
#   MINN_PHP_FREIGHTER       its root path
#   MINN_PHP_FREIGHTER_USER  an administrator there (default minn-freighter)
# A suite fails on a non-zero exit, a FAIL line or a fatal error. Nothing is
# retried: these run in the CLI process, not through the web stack, so the
# load that makes browser suites flaky does not reach them.
set -u
cd "$(dirname "$0")/.."

OUT="${1:-/tmp/minn-run-php-$(date +%Y%m%d-%H%M%S)}"
mkdir -p "$OUT"
: >"$OUT/summary.txt"
SITE="${MINN_PHP_SITE:-$(cd ../../.. && pwd)}"
NET="${MINN_PHP_NETWORK:-}"
SUB="${MINN_PHP_SUBSITE:-}"
NET2_URL="${MINN_PHP_NET2_URL:-}"
NET2_USER="${MINN_PHP_NET2_USER:-}"
FREIGHTER="${MINN_PHP_FREIGHTER:-}"
FREIGHTER_USER="${MINN_PHP_FREIGHTER_USER:-minn-freighter}"

pass=0
fail=0
skip=0
failed=()

# run <suite> <where> [wp args...]; where is single, subsite, net2 or freighter.
run() {
	local name=$1 where=$2 log args start code fails
	shift 2
	log="$OUT/$name-$where.log"
	case $where in
	single) args=(--path="$SITE") ;;
	subsite)
		if [ -z "$NET" ] || [ -z "$SUB" ]; then
			echo "SKIP  $name ($where): set MINN_PHP_NETWORK and MINN_PHP_SUBSITE" | tee -a "$OUT/summary.txt"
			skip=$((skip + 1))
			return
		fi
		args=(--path="$NET" --url="$SUB")
		;;
	net2)
		if [ -z "$NET" ] || [ -z "$NET2_URL" ] || [ -z "$NET2_USER" ]; then
			echo "SKIP  $name ($where): set MINN_PHP_NETWORK, MINN_PHP_NET2_URL and MINN_PHP_NET2_USER" | tee -a "$OUT/summary.txt"
			skip=$((skip + 1))
			return
		fi
		args=(--path="$NET" --url="$NET2_URL" --user="$NET2_USER")
		;;
	freighter)
		if [ -z "$FREIGHTER" ]; then
			echo "SKIP  $name ($where): set MINN_PHP_FREIGHTER" | tee -a "$OUT/summary.txt"
			skip=$((skip + 1))
			return
		fi
		args=(--path="$FREIGHTER" --user="$FREIGHTER_USER")
		;;
	esac
	start=$(date +%s)
	wp eval-file "tests/$name.test.php" "${args[@]}" "$@" >"$log" 2>&1
	code=$?
	fails=$(grep -c '^FAIL' "$log")
	if [ $code -ne 0 ] || [ "$fails" -gt 0 ] || grep -q 'Fatal error' "$log"; then
		echo "FAIL  $name ($where) exit=$code fails=$fails $(($(date +%s) - start))s → $log" | tee -a "$OUT/summary.txt"
		fail=$((fail + 1))
		failed+=("$name ($where)")
	else
		echo "PASS  $name ($where) $(grep -c '^PASS' "$log") checks, $(grep -c '^SKIP' "$log") skipped $(($(date +%s) - start))s" | tee -a "$OUT/summary.txt"
		pass=$((pass + 1))
	fi
}

# Single site. Suites that switch users themselves take none.
run core-icons single
run insert-examples single
run demo-bugs-backups-builders single --user=admin
run demo-bugs-bookings single
run demo-bugs-forms single --user=admin
run demo-bugs-logs single --user=admin
# SureForms, SureMails and Site Mailer rest inactive; the swap loads them for this process only.
MINN_SWAP_ADD=sureforms/sureforms.php,suremails/suremails.php,site-mailer/site-mailer.php run demo-bugs-mail-time single --user=admin --require=tests/lib/plugin-swap.php
run demo-bugs-tools single --user=admin
run egress-redaction single --user=admin
run preview-policy single --user=admin
run preview-policy-delta single --user=admin
run definition-saves single --user=admin
run duplicate-copy single --user=admin
run kernel-conformance single --user=admin
run minn-switch single --user=admin
run activity-log-kernel single --user=admin
run language-packs single
run notice-link-label single
run removed-owners single --user=admin
run roundtrip-panels single --user=admin
run roundtrip-settings single --user=admin
run route-gates single --user=admin
run security-v030-orders single
run security-v031-acf single --user=admin
run security-v031-caps single --user=admin
run security-v031-scope single --user=admin
run security-v031-wpcode single --user=admin
run security-v034-boundaries single --user=admin
run security-v042-registry single --user=admin
run security-v043-emr single --require=tests/security-v043-emr-const.php
run security-v043-rc single --user=admin
run security-v043-registry single --user=admin
run security-v044-rc single --user=admin
run security-v045-rc single --user=admin
run security-v045-delta-acf single --user=admin
run security-v045-delta-data single --user=admin
run security-v045-delta-routes single --user=admin
run security-v045-delta-surfaces single --user=admin
run security-v045-registry single --user=admin
run security-v046-kernel single --user=admin
run security-v046-registry-rest single --user=admin
run security-v046-registry-reads single --user=admin
run security-v046-prerc-core single --user=admin
run security-v046-prerc-fields single --user=admin
run security-v046-prerc-forms single --user=admin
# 301 Redirects, Simple 301 Redirects and PowerPress stay inactive on the lab; the swap loads them, and the suite passed to --require switches Rank Math's redirections module on, for this process only.
MINN_SWAP_ADD=eps-301-redirects/eps-301-redirects.php,simple-301-redirects/wp-simple-301-redirects.php,powerpress/powerpress.php run security-v046-prerc-misc single --user=admin --require=tests/lib/plugin-swap.php --require=tests/security-v046-prerc-misc.test.php
MINN_SWAP_ADD=custom-css-js/custom-css-js.php,header-footer-code-manager/99robots-header-footer-code-manager.php run security-v046-registry-writes single --user=admin --require=tests/lib/plugin-swap.php
run security-v046-rc-browser single --user=admin
run security-v046-rc-core single --user=admin
# Custom CSS & JS, Header Footer Code Manager, 301 Redirects and Simple 301 Redirects stay inactive on the lab; the swap loads them for this process only.
MINN_SWAP_ADD=custom-css-js/custom-css-js.php,header-footer-code-manager/99robots-header-footer-code-manager.php,eps-301-redirects/eps-301-redirects.php,simple-301-redirects/wp-simple-301-redirects.php run security-v046-rc-egress single --user=admin --require=tests/lib/plugin-swap.php
run security-v046-rc-fields single --user=admin
# Safe Redirect Manager stays inactive on the lab; the swap loads it for this process only.
MINN_SWAP_ADD=safe-redirect-manager/safe-redirect-manager.php run security-v046-rc-adapters single --user=admin --require=tests/lib/plugin-swap.php
# Safe Redirect Manager and Simple 301 Redirects stay inactive on the lab; the swap loads them for this process only.
MINN_SWAP_ADD=safe-redirect-manager/safe-redirect-manager.php,simple-301-redirects/wp-simple-301-redirects.php run security-v046-rc-round2 single --user=admin --require=tests/lib/plugin-swap.php --require=tests/security-v046-rc-round2.test.php
run sweep-v044 single --user=admin
run write-fences single --user=admin
run security-v047-registry single --user=admin
# Rank Math stays inactive on the lab; the swap loads it in Yoast's place for this process only.
MINN_SEO_SWAP=rank-math run security-v047-registry single --user=admin --require=tests/lib/seo-swap.php
run security-v047-registry-core single --user=admin
run security-v047-registry-forms single --user=admin
# PowerPress stays inactive on the lab; the swap loads it for this process only.
MINN_SWAP_ADD=powerpress/powerpress.php run security-v047-registry-adapters single --user=admin --require=tests/lib/plugin-swap.php
run secrets-tier-conformance single --user=admin
run settings-tier-conformance single --user=admin
run write-surface single --user=admin
run system-cache-health single --user=admin
MINN_SWAP_ADD=powerpress/powerpress.php run fields-tier-conformance single --user=admin --require=tests/lib/plugin-swap.php
# WP Mail SMTP stays inactive on the lab; the swap loads it for this process only.
MINN_SWAP_ADD=wp-mail-smtp/wp_mail_smtp.php run security-v047-registry-egress single --user=admin --require=tests/lib/plugin-swap.php
run security-v047-rc-core single --user=admin
run security-v047-rc-lows single --user=admin
# WPCode stays inactive on the lab; the swap loads it for this process only. The suite defines DISALLOW_FILE_EDIT at its end.
MINN_SWAP_ADD=insert-headers-and-footers/ihaf.php run security-v047-rc-adapters single --user=admin --require=tests/lib/plugin-swap.php
run security-v048-registry single --user=admin
run security-v048-rc single --user=admin
run security-v049-registry-mail single --user=admin
run security-v049-registry-gates single --user=admin
# SEOPress and SureRank stay inactive on the lab; the swap loads each in Yoast's place for this process only.
MINN_SEO_SWAP=seopress run security-v049-registry-gates single --user=admin --require=tests/lib/seo-swap.php
MINN_SEO_SWAP=surerank run security-v049-registry-gates single --user=admin --require=tests/lib/seo-swap.php
MINN_SWAP_ADD=insert-headers-and-footers/ihaf.php run security-v049-registry-secrets single --user=admin --require=tests/lib/plugin-swap.php
run security-v049-registry-followups single --user=admin
# Post SMTP, SureMails and Site Mailer stay inactive on the lab; the swap loads them for this process only.
MINN_SWAP_ADD=post-smtp/postman-smtp.php,suremails/suremails.php,site-mailer/site-mailer.php run security-v049-registry-followups single --user=admin --require=tests/lib/plugin-swap.php
# Custom CSS & JS is kept inactive here; its section loads it for the run.
MINN_SWAP_ADD=custom-css-js/custom-css-js.php,header-footer-code-manager/99robots-header-footer-code-manager.php run security-v049-rc single --user=admin --require=tests/lib/plugin-swap.php
# The RC4 hunt: defaults a body left out, and what a detail view writes or prints. Rank Math's section needs the swap.
run security-v049-hunt single --user=admin
run security-v049-sweep single --user=admin
run security-v050-registry single --user=admin
MINN_SEO_SWAP=rank-math run security-v049-hunt single --user=admin --require=tests/lib/seo-swap.php
# Header Footer Code Manager stays inactive on the lab; the swap loads it for this process only.
MINN_SWAP_ADD=header-footer-code-manager/99robots-header-footer-code-manager.php run hfcm-storage single --user=admin --require=tests/lib/plugin-swap.php
# The SEO panel's per-type switch, once per provider: Yoast resident, the rest swapped in for this process only.
run seo-box-gate single --user=admin
MINN_SEO_SWAP=rank-math run seo-box-gate single --user=admin --require=tests/lib/seo-swap.php
MINN_SEO_SWAP=seopress run seo-box-gate single --user=admin --require=tests/lib/seo-swap.php
MINN_SEO_SWAP=siteseo run seo-box-gate single --user=admin --require=tests/lib/seo-swap.php
run seo-box-gate single --user=admin --require=tests/lib/aioseo-swap.php

# A network, from a site that is not the main one.
run route-gates subsite --user=admin
run kernel-conformance subsite --user=admin
run settings-tier-conformance subsite --user=admin
run write-surface subsite --user=admin
run egress-redaction subsite --user=admin
run write-fences subsite --user=admin
run multisite-db-redaction subsite --user=admin
run multisite-languages subsite --user=admin
run multisite-network-caps subsite --user=admin
run multisite-users subsite --user=admin
run security-v030-wsal subsite
run security-v031-add-existing subsite --user=admin
run security-v043-registry subsite --user=admin
run security-v044-rc subsite --user=admin
run security-v045-rc subsite --user=admin
run security-v045-delta-data subsite --user=admin
run security-v045-delta-routes subsite --user=admin
run security-v045-delta-surfaces subsite --user=admin
run security-v050-registry subsite --user=admin
run security-v046-registry-rest subsite --user=admin
run security-v046-registry-reads subsite --user=admin
run security-v046-rc-core subsite --user=admin
run security-v046-rc-adapters subsite --user=admin
run security-v046-rc-round2 subsite --user=admin
run security-v047-rc-adapters subsite --user=admin
run security-v045-delta-surfaces net2
run multi-network-system net2
run security-v046-registry-rest net2
# One Time Login stays inactive on the second network; the swap loads it for this process only.
MINN_SWAP_ADD=one-time-login/one-time-login.php run security-v047-rc-lows net2 --require=tests/lib/plugin-swap.php

# A WP Freighter install.
run security-v047-rc-lows freighter

# roundtrip-surfaces replays bodies a browser run captured; see its header.
echo "SKIP  roundtrip-surfaces: needs a browser capture first; run ./roundtrip.sh" | tee -a "$OUT/summary.txt"

echo "PHP suites: $pass passed, $fail failed, $((skip + 1)) skipped → $OUT" | tee -a "$OUT/summary.txt"
for f in "${failed[@]+"${failed[@]}"}"; do
	echo "  failed: $f" | tee -a "$OUT/summary.txt"
done
[ $fail -eq 0 ]
