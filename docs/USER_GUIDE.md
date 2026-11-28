# User guide
Open the HTTPS site, enter the API key and select Connect. The demo room displays a simulated reading. Plus/minus changes the target; Off and Schedule change simulated modes. No physical device is controlled. API Explorer executes read-only sample requests. The key stays in page memory and is cleared on reload. Do not share it. There is no live provider, login UI, history or PWA yet.

## URL auto-connect
Use `/app.html#api_key=YOUR_API_KEY` (recommended) or `/app.html?api_key=YOUR_API_KEY` (development compatibility only). The key is removed from the address bar and sent in the Authorization header for API requests. Query parameters can already be recorded in access logs; fragments can still be exposed in bookmarks, clipboard or browser history. Treat links as passwords. No persistent browser storage is used. Disconnect clears the in-memory key. Reload using the original credential-bearing link to reconnect.
