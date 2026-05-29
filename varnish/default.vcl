vcl 4.1;

backend default {
    .host = "wordpress_nginx";
    .port = "80";
}

sub vcl_recv {
    # Do not cache logged-in users or admin pages
    if (req.http.Cookie ~ "wordpress_logged_in_" || req.url ~ "wp-admin" || req.url ~ "preview=true") {
        return (pass);
    }
}

sub vcl_backend_response {
    set beresp.ttl = 120s;
}

sub vcl_deliver {
    if (obj.hits > 0) {
        set resp.http.X-Cache = "HIT";
    } else {
        set resp.http.X-Cache = "MISS";
    }
}