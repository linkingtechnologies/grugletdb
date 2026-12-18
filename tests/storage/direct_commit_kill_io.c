/* SPDX-License-Identifier: LGPL-3.0-only
 * Test-only LD_PRELOAD syscall fault injector for Linux/glibc.
 * Never load in production. Arms only after the worker sets GRUGLET_IO_TRACE.
 */
#define _GNU_SOURCE
#include <dlfcn.h>
#include <errno.h>
#include <fcntl.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>
#include <signal.h>
static unsigned count=0;
static int inject(const char *op,const char *path){
    const char *trace=getenv("GRUGLET_IO_TRACE"); if(!trace||!*trace)return 0;
    const char *target=getenv("GRUGLET_IO_PATH"),*which=getenv("GRUGLET_IO_OP"),*nth=getenv("GRUGLET_IO_NTH");
    int fail=0;
    if(which&&target&&nth&&!strcmp(op,which)&&(!strcmp(target,"*")||!strcmp(path,target))){
        unsigned long at=strtoul(nth,NULL,10);const char *persist=getenv("GRUGLET_IO_PERSIST");++count;
        fail=count==at||(persist&&!strcmp(persist,"1")&&count>=at);
    }
    int saved=errno; int fd=open(trace,O_WRONLY|O_CREAT|O_APPEND|O_CLOEXEC,0600);
    if(fd>=0){char buf[8192];int n=snprintf(buf,sizeof buf,"%s\t%s\t%s\n",op,path,fail?"KILL":"CALL");if(n>0&&n<(int)sizeof buf)(void)write(fd,buf,n);close(fd);}
    if(fail)kill(getpid(),SIGKILL);
    errno=fail?EIO:saved;return fail;
}
int fsync(int fd){int (*real)(int)=dlsym(RTLD_NEXT,"fsync");char proc[64],path[4096];snprintf(proc,sizeof proc,"/proc/self/fd/%d",fd);ssize_t n=readlink(proc,path,sizeof path-1);if(n<0)strcpy(path,"<unknown>");else path[n]=0;if(inject("fsync",path))return -1;return real(fd);}
int rename(const char *a,const char *b){int (*real)(const char*,const char*)=dlsym(RTLD_NEXT,"rename");if(inject("rename",b))return -1;return real(a,b);}
int unlink(const char *a){int (*real)(const char*)=dlsym(RTLD_NEXT,"unlink");if(inject("unlink",a))return -1;return real(a);}
