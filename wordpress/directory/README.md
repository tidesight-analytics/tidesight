# The plugin on wordpress.org

The WordPress plugin directory has a copy of its own: `python tools/build_wordpress.py --org` writes it (`_wordpress/tidesight/` and `tidesight-wordpress-org.zip`). It is the same plugin without its updater (`includes/Updates.php`, `Update URI`), because WordPress.org updates what it hosts. This folder holds what the directory's page shows and the plugin does not contain: the icon, the banner and the screenshots, made by `pictures.mjs`.

## To submit it, once

1. The version is released: WordPress.org asks for public sources, and the readme links to them.
2. `Contributors:` in `wordpress/readme.txt` is the account's user name on wordpress.org.
3. The upload runs [Plugin Check](https://wordpress.org/plugins/plugin-check/) and refuses errors. The same check, in a WordPress that has it:

   ```
   wp plugin check _wordpress/tidesight --slug=tidesight --categories=plugin_repo --exclude-checks=prefixing \
     --error-severity=7 --warning-severity=6 --include-low-severity-errors
   ```

   No record may be of type `ERROR`. Those of type `ERROR_LOW_SEVERITY` are read by the reviewers: they come from Tidesight's own files, which work without WordPress too, and keep SQLite files that WordPress's functions cannot open.
4. Upload the zip at [wordpress.org/plugins/developers/add](https://wordpress.org/plugins/developers/add/), with the note below. The answer comes by email.

> Tidesight is one program that also runs without WordPress. engine/ is its analysis, translated from Python by tools/py2php in the public repository; collector/ receives visits, and answers without loading WordPress so that a visit costs a few milliseconds. The readme's "Source code" section says where each folder comes from and how to build this exact zip.
>
> - PDO is used only for Tidesight's own SQLite files, in a private folder of wp-content/uploads. WordPress's database is reached only through $wpdb.
> - Every request to another service goes through the WordPress HTTP API, and only after the site's owner switched on what needs it.
> - The dashboard's frame is a page of the plugin's own folder; admin-ajax.php checks the capability and a nonce before anything else.
> - One small file is written in the site's main folder to receive visits; it is deleted on deactivation. The readme says so.

## At each release, once it is accepted

The directory is an SVN repository (`https://plugins.svn.wordpress.org/tidesight`), with a password made for it in the account's settings on wordpress.org:

```
svn checkout https://plugins.svn.wordpress.org/tidesight svn
rsync -a --delete _wordpress/tidesight/ svn/trunk/
cp wordpress/directory/*.png svn/assets/
cd svn
svn add --force trunk assets
svn status | awk '/^!/ {print $2}' | xargs -r svn delete
svn copy trunk tags/X.Y.Z
svn commit -m "X.Y.Z"
```

**The first time, send people there.** The plugin's page is then `https://wordpress.org/plugins/tidesight/`, and it installs by its name (Plugins → Add New → search for Tidesight; `wp plugin install tidesight --activate`). Say so first, and keep the zip for those who want the copy from GitHub, in: the WordPress card of `site/index.html` (its link becomes the plugin's page), the table of `README.md`, `INSTALL.md` (the table and A), and "Install" in `docs/wordpress.md`.

The readme's `Stable tag` is the version the build writes, so `tags/X.Y.Z` must exist. Look at `Tested up to` and the changelog in `wordpress/readme.txt` first.
