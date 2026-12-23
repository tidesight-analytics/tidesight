# Tidesight on a host with PHP

The PHP edition is the whole of Tidesight for hosts that run PHP and nothing else: cPanel, Plesk, hPanel, or a folder reached by FTP. The same collector, analysis, dashboard and API as the Python edition, with nothing to configure: no database to create, no cron job, no command line.

It needs PHP 8.2 or later (64-bit) with SQLite and mbstring, which nearly every host offers. **It does not install on an older PHP**, which gets no more security fixes: the version is one setting in the host's control panel. Tidesight checks it on the first visit, and says what is missing. For a WordPress website, take [the plugin](wordpress.md) instead.

## Install

1. **Make a place for it.** The best is a subdomain with HTTPS, `stats.example.com`, whose folder is empty. An empty folder of the website works too: `example.com/stats`.
2. **Upload.** Download [tidesight-php.zip](https://github.com/tidesight-analytics/tidesight/releases/latest/download/tidesight-php.zip) and unpack it in that folder with the host's file manager (Upload, then Extract). By FTP: unpack it on your computer, and upload what is in it. Over SSH:
   ```sh
   cd ~/stats.example.com
   curl -LO https://github.com/tidesight-analytics/tidesight/releases/latest/download/tidesight-php.zip
   unzip -q tidesight-php.zip && rm tidesight-php.zip
   ```
   The folder then holds `index.php`, `.htaccess`, `.user.ini` and `tidesight/`. File managers and FTP programs may hide the two names that begin with a dot: make sure that they are there.
3. **Open the address.** Tidesight makes its data folder there, `data-` and sixteen random letters and digits, and asks for a setup code: it is in that folder, in the file `setup-code.txt`. The code proves that the installation is yours; bots find new websites within minutes. Then choose a name and a password.
4. **Add your website:** Properties → Add property. It gives the line to paste in the `<head>` of its pages, and turns green when the first visit arrives.

## What happens by itself

- **The jobs.** Reports are made once a minute at most, right after a request that was answered, so no visitor waits for them. A website without any visit has nothing to do. With a cron job they also run in quiet hours: open `https://stats.example.com/jobs` every few minutes (`curl -s https://stats.example.com/jobs`). Long work, such as computing all reports again after an update, is done in slices of a few seconds: the Status page shows how far it is.
- **Privacy of the data.** `.htaccess` sends every request to Tidesight, so that no file of the folder is ever handed out. Tidesight checks it from the outside every ten minutes, and stops if the web server ignores it. Even then nobody can ask for the databases: the name of their folder is random, and Tidesight tells it to nobody who has not signed in.
- **New versions.** They install themselves two days after they come out, or at once when you click **Update** on the Status page. Tidesight downloads the version, checks that this website's PHP takes it, puts it in the place of `tidesight/` and keeps the previous one beside it, in `tidesight.previous/`, which comes back if the website stops answering, even when the host cut the update short. A version whose first number is new (2.0 after 1.9) waits for you, and a switch on the Status page leaves them all to you. By hand: unpack the new zip in the same folder, over the old files; the data folder is not in it. To go back to the version before: rename `tidesight/` to something else, and `tidesight.previous/` to `tidesight/`.

## nginx

nginx does not read `.htaccess`. On a server of your own, send everything to `index.php`:

```nginx
server {
    server_name stats.example.com;
    root /var/www/stats.example.com;
    client_max_body_size 20m;

    location / {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }
}
```

## Keep the data elsewhere

To keep the databases out of the website's folder:

1. Copy the file `tidesight.toml` from the folder `data-…` to the website's folder, beside `index.php`, and say in the copy where the data will be:

```toml
data_dir = "/home/USER/tidesight-data"
log_file = "/home/USER/tidesight-data/tidesight.log"
```

2. Move the folder `data-…` there, under that name. Until it is there, Tidesight stops and says so: the visitors' browsers keep what they have to send.

All settings, for `tidesight.toml` wherever it is: [`configuration.md`](configuration.md). A Python installation and a PHP one read the same files: the data can move from one to the other.

## If something is wrong

- **"Tidesight cannot run here yet":** the page says what this PHP lacks. The host's panel usually has the choice of the PHP version and its extensions.
- **"Tidesight has stopped: its files could be downloaded":** the web server ignores `.htaccess`, or it is missing from the folder. Upload it again (it is in the zip), or see nginx above.
- **The browser's console shows a refused request, then the same one passing:** the host's firewall (ModSecurity) takes some requests for attacks. Tidesight sends those again in a form that passes, and keeps to it for a day. Nothing is needed; where the host's panel can turn the firewall off for this address, pages load a little faster.
- **A white page or an error 500:** the reason is in the PHP error log of the host's panel, and in `tidesight.log`, in the data folder.
- **"This website runs PHP …, older than this version of Tidesight is made for":** the host changed PHP, or you did. Tidesight goes on recording and reporting, on PHP 7.4 and later, and installs no version that needs a newer PHP. Choose PHP 8.2 or later when you can; if something stopped working when it changed, go back to the PHP the website had, or restore the host's backup from before. A newer PHP than the ones Tidesight was tested with needs nothing.
- **Reports stay empty while visits arrive:** the website cannot open its own address, and its PHP cannot work after it answered. Add the cron job above.
- **Countries are missing:** the location databases (about 180 MB on the disk) are downloaded in the first hour, a piece at a time. The Status page shows them; a host that forbids outgoing connections cannot get them: upload the files to the folder `geo` of the data folder then ([`configuration.md`](configuration.md)).

## How it is made

`python tools/build_php.py` translates `server/python` to PHP and adds the PHP collector, the dashboard and the tracker as they are: [`tools/py2php`](../tools/py2php/README.md). There is no second program to maintain, and the same tests run on both.
