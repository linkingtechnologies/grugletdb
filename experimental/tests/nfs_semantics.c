/* SPDX-License-Identifier: LGPL-3.0-only
 * Original Linux/glibc laboratory: enforce writable exclusive flock and
 * inject lost rename replies. Not an NFS server or a durability simulator. */
#define _GNU_SOURCE
#include <dlfcn.h>
#include <errno.h>
#include <fcntl.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/file.h>
#include <unistd.h>
static int injected;
static int armed(void){const char *p=getenv("GDB_M115_ARM");return p&&access(p,F_OK)==0;}
static int ends(const char *s,const char *suffix){size_t n=strlen(s),m=strlen(suffix);return n>=m&&!strcmp(s+n-m,suffix);}
int flock(int fd,int op){int(*real)(int,int)=dlsym(RTLD_NEXT,"flock");if((op&LOCK_EX)&&((fcntl(fd,F_GETFL)&O_ACCMODE)==O_RDONLY)){fprintf(stderr,"M115 rejected read-only exclusive flock\n");errno=EBADF;return -1;}return real(fd,op);}
int rename(const char *a,const char *b){int(*real)(const char*,const char*)=dlsym(RTLD_NEXT,"rename");const char *mode=getenv("GDB_M115_MODE");
 if(!injected&&mode&&armed()&&((!strcmp(mode,"head")&&ends(b,"/HEAD"))||(!strcmp(mode,"checkpoint")&&ends(b,"/CHECKPOINTS"))||(!strcmp(mode,"request")&&strstr(b,"/group/request-")))){
  int rc=real(a,b);if(rc==0){injected=1;fprintf(stderr,"M115 lost rename reply: %s\n",mode);errno=EIO;return -1;}return rc;
 }return real(a,b);
}
int fsync(int fd){int(*real)(int)=dlsym(RTLD_NEXT,"fsync");const char *mode=getenv("GDB_M115_MODE");char proc[64],path[4096];snprintf(proc,sizeof(proc),"/proc/self/fd/%d",fd);ssize_t n=readlink(proc,path,sizeof(path)-1);if(n>=0){path[n]='\0';if(strstr(path,"/group/.request-")){if(!injected&&mode&&armed()&&!strcmp(mode,"request-sync")){injected=1;fprintf(stderr,"M115 request sync EIO\n");errno=EIO;return -1;}fprintf(stderr,"M115 request sync observed\n");}}return real(fd);}
