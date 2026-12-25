# Deferred Image Processing - TYPO3 CMS extension

## What does it do?

The extension defers the image processing from during page generation to
when the image is actually requested from the client (browser). When the image
is processed and placed in the storage's processed folder, it will not be
processed again, until it is deleted or all processed images are cleared.

This is useful on sites with lots of images on one page.
Instead of generating one image after another, leading to a massive delay in
page generation speed, the image processing load is split to the available PHP
processes and thereby to multiple CPU cores.

## TYPO3 CMS & PHP version compatibility

### TYPO3 CMS

| Extension ↓ / TYPO3 → | 10.4 | 11.5 | 12.4 | 13.4 | 14.4 |
|-----------------------|:----:|:----:|:----:|:----:|:----:|
| 1.0.0                 |  ✅  |  ❌  |  ❌  |  ❌  |  ❌  |
| 1.1.0                 |  ✅  |  ✅  |  ❌  |  ❌  |  ❌  |
| 2.0.0                 |  ❌  |  ✅  |  ✅  |  ❌  |  ❌  |
| 3.0.0                 |  ❌  |  ❌  |  ✅  |  ✅  |  ✅  |

### PHP

| Extension ↓ / PHP → | 7.2  | 7.3  | 7.4  | 8.0  | 8.1  | 8.2  | 8.3  | 8.4  |
|---------------------|:----:|:----:|:----:|:----:|:----:|:----:|:----:|:----:|
| 1.0.0               |  ✅  |  ✅  |  ✅  |  ❌  |  ❌  |  ❌  |  ❌  |  ❌  |
| 1.1.0               |  ✅  |  ✅  |  ✅  |  ✅  |  ✅  |  ✅  |  ✅  |  ✅  |
| 2.0.0               |  ❌  |  ❌  |  ✅  |  ✅  |  ✅  |  ✅  |  ✅  |  ✅  |
| 3.0.0               |  ❌  |  ❌  |  ❌  |  ❌  |  ✅  |  ✅  |  ✅  |  ✅  |

## Installation & configuration

The extension is available from packagist.org
```sh
composer require webcoast/deferred-image-processing
```
or from TYPO3 extension repository.

A database update is necessary to create the processing column `sys_file_processedfile.processed`.

```sh
./vendor/bin/typo3 database:updateschema
```

When updating from 3.0.4 or earlier, the existing processed files are still in the processing
queue afterwards. The upgrade wizard `deferredImageProcessing_dequeueExistingFiles` removes them,
on large tables preferably on the command line:

```sh
./vendor/bin/typo3 upgrade:run deferredImageProcessing_dequeueExistingFiles
```

### RewriteRule for `apache`

If using the default htaccess file which is shipped with TYPO3,
then there is a rule which stops all further processing
of static files which are not found:

```apacheconf
# Stop rewrite processing, if we are in any other known directory
# NOTE: Add your additional local storages here
RewriteRule ^(?:fileadmin/|typo3conf/|typo3temp/|uploads/) - [L]
```

But for this extension to process the request - if no prepared image was found - needs to be redirected to `index.php` and is then handled by the middleware on the fly.
So make sure to add a rule like this *before* the blocking rule above:

```apacheconf
  # EXT:deferred-image-processing
  # NOTE: Speed up ^Production w/ ..
  #RewriteCond %{HTTP_ACCEPT} ^image/
  RewriteCond %{REQUEST_FILENAME} !-f
  RewriteRule /_processed_/.+_([0-9a-f]{10})\.([a-z]+)$ %{ENV:CWD}index.php?dip[chk]=$1&dip[ext]=$2 [END]
```
URL/HASH ref. @ [`Resource/Processing/AbstractTask`](https://github.com/TYPO3/typo3/blob/12.4/typo3/sysext/core/Classes/Resource/Processing/AbstractTask.php#L79-L103)

### RewriteRule for `nginx`

There are two ways to pass the requests to TYPO3. Use only one of them.

#### Option 1: `rewrite` (recommended)

```nginx
  # EXT:deferred-image-processing
  if (!-f $request_filename) {
    rewrite "/_processed_/.+_([0-9a-f]{10})\.([a-z]+)$" /index.php?dip[chk]=$1&dip[ext]=$2 last;
  }
```

Add this to the `server` block. The position does not matter, as `nginx` evaluates it before it selects
a `location`. Existing images are still delivered by your other `location` blocks, including the headers
set there, e.g. the `Content-Security-Policy` for `fileadmin`.

#### Option 2: `location`

```nginx
  # EXT:deferred-image-processing
  location ~ "/_processed_/.+_([0-9a-f]{10})\.([a-z]+)$" {
    try_files $uri /index.php?dip[chk]=$1&dip[ext]=$2;
  }
```

The position is important here: `nginx` uses the first regular expression that matches. Add this *before*
any other `location ~` block that matches the same files, e.g. a block for `fileadmin`. Otherwise, missing
images are answered with a 404. Headers set in those other blocks are not applied to processed images, so
repeat them here if you need them.

### Adapting the rules

This applies to both `apache` and `nginx`.

* **No `fileadmin`:** the rules only look for the processing folder. File storages can be located in any
  directory, and this way the rules work for all of them.
* **No list of file extensions:** the extension checks itself whether the requested image format is supported,
  and answers all other requests with a 404. New formats do not require a change of the rules.
* **Different processing folder:** `_processed_` is the default folder for processed files. If you have
  configured another one in the file storage record, replace `_processed_` in the rule with the name of your
  folder. If your storages use different folders, list all of them, e.g. `/(?:_processed_|_images_)/`
  instead of `/_processed_/`. Keep the `?:`, as the rules rely on the numbering of the other groups.

### Plain 404 response (optional)

Requests to processed images, which are neither on disk nor known in `sys_file_processedfile`, are
answered with the site's 404 error handling. With a page-based error handler (`errorHandler: Page`),
every such request renders the full error page in a sub-request, only to deliver HTML to an `<img>` tag.
On sites with a lot of traffic to missing images (outdated links, crawlers, cleared processed files),
this is expensive.

Enable `plainNotFoundResponse` in the extension configuration (Admin Tools > Settings > Extension
Configuration) to answer these requests with an empty `404` response instead:

```php
$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['deferred_image_processing']['plainNotFoundResponse'] = true;
```

### Disable deferred processing for certain images (optional)

The `ShouldDeferEvent` is dispatched for every image that is about to be deferred. An event listener
can call `setShouldDefer(false)` to have the image processed immediately during page rendering instead.
The processing task, with the original file and the processing configuration, is available through
`getTask()`.

This example disables deferred processing for a whole site, e.g. because it is used with `EXT:headless`:

```php
<?php

declare(strict_types=1);

namespace Vendor\MyExtension\EventListener;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use WEBcoast\DeferredImageProcessing\Event\ShouldDeferEvent;

final class DisableDeferredProcessingForSite
{
    #[AsEventListener]
    public function __invoke(ShouldDeferEvent $event): void
    {
        $site = $GLOBALS['TYPO3_REQUEST']->getAttribute('site');
        if ($site?->getIdentifier() === 'my-site') {
            $event->setShouldDefer(false);
        }
    }
}
```

The `AsEventListener` attribute is available from TYPO3 13 on. In TYPO3 12, register the listener in the
`Configuration/Services.yaml` of your extension instead:

```yaml
  Vendor\MyExtension\EventListener\DisableDeferredProcessingForSite:
    tags:
      - name: event.listener
        event: WEBcoast\DeferredImageProcessing\Event\ShouldDeferEvent
```

### Processing queue (optional)

The deferred images are marked in the `sys_file_processedfile` table by setting the
`processed` column to `0`. To process deferred images in the background, you can use
the `deferred_image_processing:process` command, which can be run with a cronjob or
be executed via the TYPO3 CMS scheduler.

This step is completely optional and not mandatory for the extension to work.

```shell
# Process limiting to 10 items
./vendor/bin/typo3 deferred_image_processing:process

# Process limiting to  5 items
./vendor/bin/typo3 deferred_image_processing:process 5

# Process all pending items
./vendor/bin/typo3 deferred_image_processing:process 0
```

### Updating from 3.0.4 or earlier

Up to version 3.0.4, rendering a deferred image created a second record in `sys_file_processedfile`,
and the processing queue rendered its images to files that were never requested. The upgrade wizard
`deferredImageProcessing_removeDuplicates` removes these records and files, but keeps files still
used by another record. On large tables, run it on the command line:

```shell
./vendor/bin/typo3 upgrade:run deferredImageProcessing_removeDuplicates
```

## Documentation

As the extension does everything itself automatically, there is no need
for further documentation. If you feel, a documentation could be helpful,
please contact me or open an issue with your question.

## Contributing

If you find a bug of want to improve the extension, you're free to fork it
and provide a pull request with your changes. If you don't have the resources
or knowledge, open an issue.

## License

© 2020, WEBcoast

This program is free software: you can redistribute it and/or modify it under
the terms of the GNU General Public License as published by the Free Software
Foundation, either version 3 of the License, or (at your option) any later version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY
WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A
PARTICULAR PURPOSE. See the GNU General Public License for more details.

You should have received a copy of the GNU General Public License along with this
program. If not, see http://www.gnu.org/licenses/.
